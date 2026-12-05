<?php

/*!
 * SynapseMail
 * Copyright (c) 2026 SynapseCyber.io.
 * Developed by Milad Ahmadipour (https://milad.io).
 *
 * This file is part of SynapseMail, which is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by the Free Software Foundation,
 * either version 3 of the License, or (at your option) any later version. It is distributed WITHOUT
 * ANY WARRANTY; see the GNU General Public License for details: https://www.gnu.org/licenses/
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * SynapseMail core: product version, client IP, per-account colour theme, "remember this device"
 * sessions and the security passcode (a numeric second step after the IMAP password).
 */
require_once __DIR__ . '/lib/synapse_totp.php';
require_once __DIR__ . '/lib/synapse_secret.php';
require_once __DIR__ . '/lib/synapse_gate.php';
require_once __DIR__ . '/lib/synapse_atomic.php';
require_once __DIR__ . '/lib/synapse_look.php';
require_once __DIR__ . '/lib/synapse_schema.php';
require_once __DIR__ . '/lib/synapse_keys.php';
require_once __DIR__ . '/lib/synapse_devices.php';
require_once __DIR__ . '/lib/synapse_update.php';

class synapse_core extends rcube_plugin
{
    // bump on every release (3.x from the first public release)
    public const VERSION = '3.7.0';
    // Cyber styles, then Lumen styles (the design is the "lumen-" prefix)
    public const THEMES = [...synapse_look::CYBER, ...synapse_look::LUMEN];

    // "remember this device": sliding window, renewed while the account is used
    public const REMEMBER_SECONDS = 15 * 86400;
    // normal sessions: idle timeout (config session_lifetime is the 15-day ceiling for remembered ones)
    public const IDLE_SECONDS = 30 * 60;

    // passcode policy
    public const PIN_INTERVALS = ['login', '3', '7', '30'];
    public const PIN_TRIES_PER_SESSION = 5;
    public const PIN_FAILS_BEFORE_LOCK = 10;
    public const PIN_FAIL_LOCK_SECONDS = 3600;

    // authenticator (TOTP) 2FA; policy comes from config synapse_2fa_policy
    public const OTP_POLICIES = ['off', 'optional', 'required'];
    public const OTP_TRIES_PER_SESSION = 5;
    public const OTP_FAILS_BEFORE_LOCK = 10;
    public const PIN_FORGOT_LOCK_SECONDS = 86400;
    public const PROMPT_EVERY_SECONDS = 3 * 86400;
    public const PROMPT_MAX_SKIPS = 3;
    public const DEVICE_COOKIE = synapse_devices::COOKIE;

    // sign-in throttling, on top of core's per-account 3 failures/minute (which only covers known accounts)
    public const RL_WINDOW = 900;
    public const RL_BLOCK_SECONDS = 900;
    public const RL_LIMITS = [
        'uip' => 5,    // one account from one IP
        'ip' => 20,    // any accounts from one IP (password spraying)
        'user' => 20,  // one account from many IPs (distributed guessing)
        'pinip' => 20, // wrong passcodes from one IP, across sessions
        'otpip' => 20, // wrong authenticator codes from one IP, across sessions
        'admin' => 5, // admin panel sign-in failures per admin name
        'admip' => 10, // admin panel sign-in failures per IP
        'admstep' => 5, // admin panel: wrong authenticator codes when confirming a restore, update, backup or new codes
        'pwuser' => 5, // password change attempts per account (protects against guessing the current password)
        'sadetect' => 30, // Send As: settings lookups per user
        'satest' => 15, // Send As: failed server tests per user (each one connects to another server)
        'sacode' => 5, // Send As: code mails per user
        'sainbox' => 15, // other inboxes: failed sign-in tests per user
        'tgtacct' => 5, // Send As and other-inbox tests: failed sign-ins to one target account, across all users
        'tgtip' => 20, // the same tests: failed sign-ins from one client IP, any target
        'stepup' => 5, // wrong passwords or codes when confirming a security change, per user
    ];

    // sign-in attempt taken in authenticate(), settled by login_after() or login_failed()
    private $rl_login_taken = null;

    // the skin saves the chosen theme with rcmail.save_pref() (core reads this before init()); synapse_look_seen marks
    // the one-time look chooser (Lumen or Cyber) as done
    public $allowed_prefs = ['synapse_theme', 'synapse_ui', 'synapse_look_seen'];

    // requests allowed while the passcode gate is up
    private const GATE_ACTIONS = ['plugin.synapse-gate', 'plugin.synapse-pin-status', 'plugin.synapse-pin-verify', 'plugin.synapse-pin-forgot',
        'plugin.synapse-otp-verify', 'plugin.synapse-otp-enroll'];

    public function init()
    {
        $rcmail = rcmail::get_instance();

        $this->add_hook('login_after', [$this, 'login_after']);
        $this->add_hook('startup', [$this, 'startup']);
        $this->add_hook('authenticate', [$this, 'authenticate']);
        $this->add_hook('login_failed', [$this, 'login_failed']);
        $this->add_hook('password_change', [$this, 'password_changed']);
        $this->add_hook('preferences_update', [$this, 'preferences_update']);
        $this->add_hook('send_page', [$this, 'render_title']);
        $this->security_headers();
        self::recover_update();
        self::ensure_schema();
        self::ensure_roundcube_schema();
        self::ensure_keys();
        $this->init_session_lifetime($rcmail);

        foreach (['gate', 'pin-status', 'pin-verify', 'pin-forgot', 'pin-save', 'pin-remove', 'pin-prompt', 'security', 'appearance',
            'otp-verify', 'otp-enroll', 'otp-recovery', 'otp-disable', 'stepup', 'device-remove', 'session-end'] as $action) {
            $this->register_action('plugin.synapse-' . $action, [$this, 'action_' . str_replace('-', '_', $action)]);
        }
        require_once __DIR__ . '/lib/synapse_sendas.php';
        require_once __DIR__ . '/lib/synapse_inbox.php';
        require_once __DIR__ . '/lib/synapse_background.php';
        (new synapse_sendas($this))->init();
        (new synapse_inbox($this))->init();
        (new synapse_background($this))->init();
        // search operators through Roundcube's own parser (CE-013); in: sets the scope before the search runs
        require_once __DIR__ . '/lib/synapse_search.php';
        $this->add_hook('mail_search_option', ['synapse_search', 'option_hook']);
        $this->add_hook('imap_search_before', ['synapse_search', 'search_before']);
        $this->add_hook('login_after', ['synapse_search', 'login_after']);
        synapse_search::scope();
        synapse_search::recent_start();
        $this->register_action('plugin.synapse-search-recent', ['synapse_search', 'action_recent']);
        // VIP senders (CE-006): Settings > Mailbox View, the crown in the reader, and is:vip
        require_once __DIR__ . '/lib/synapse_vip.php';
        $this->add_hook('preferences_list', ['synapse_vip', 'preferences_list']);
        $this->add_hook('preferences_save', ['synapse_vip', 'preferences_save']);
        $this->register_action('plugin.synapse-vip', ['synapse_vip', 'action_set']);
        synapse_vip::page_env();
        require_once __DIR__ . '/lib/synapse_saved.php';
        $this->register_action('plugin.synapse-saved', ['synapse_saved', 'action']);
        synapse_saved::page_env();
        require_once __DIR__ . '/lib/synapse_contacts.php';
        $this->add_hook('message_sent', ['synapse_contacts', 'message_sent']);
        $this->add_hook('contact_exists', ['synapse_contacts', 'contact_exists']);
        $this->add_hook('preferences_list', ['synapse_contacts', 'preferences_list']);
        $this->add_hook('preferences_save', ['synapse_contacts', 'preferences_save']);
        require_once __DIR__ . '/lib/synapse_notify.php';
        $this->add_hook('preferences_list', ['synapse_notify', 'preferences_list']);
        $this->add_hook('preferences_save', ['synapse_notify', 'preferences_save']);
        synapse_notify::page_env();
        // mailbox backups (CE-015): "Include my mailbox in backups" in Settings, the backup list after a sign-in, and R4
        // mailboxes backed up in short steps on the webmail's refresh
        require_once __DIR__ . '/lib/synapse_backupprefs.php';
        $this->add_hook('preferences_list', ['synapse_backupprefs', 'preferences_list']);
        $this->add_hook('preferences_save', ['synapse_backupprefs', 'preferences_save']);
        $this->add_hook('login_after', ['synapse_backupprefs', 'login_after']);
        $this->add_hook('password_change', ['synapse_backupprefs', 'password_change']);
        $this->add_hook('refresh', ['synapse_backupprefs', 'refresh']);
        // the RTF body of an Outlook winmail.dat as a download (Roundcube's RTF converter is not shipped, B3)
        require_once __DIR__ . '/lib/synapse_tnef.php';
        $this->add_hook('message_load', ['synapse_tnef', 'message_load']);

        if (empty($rcmail->output)) {
            return;
        }

        // skin + plugin texts, also sent to the browser (ui.js reads them with rcmail.gettext); the Lumen design shows
        // the HUD's upper-case texts in sentence case
        $texts = $rcmail->read_localization(realpath(__DIR__ . '/localization'));
        $lumen = self::lumen_active($rcmail);
        $add = [];
        foreach ($texts as $key => $value) {
            $add['synapse_core.' . $key] = $lumen ? synapse_look::text((string) $value) : $value;
        }
        $rcmail->load_language($_SESSION['language'] ?? null, $add);
        $rcmail->output->add_label(array_keys($add));
        $rcmail->output->set_env('synapse_labels', $lumen ? 'lumen' : 'cyber'); // a design switch reloads the page
        $rcmail->output->set_env('synapse_version', self::VERSION);
        $rcmail->output->add_handler('synapseservicename', [$this, 'service_name_html']);
        if ($rcmail->task === 'login' && $rcmail->output->type === 'html') {
            // "Welcome to <mail service name>" instead of the product name
            $rcmail->output->set_pagetitle($rcmail->gettext(['name' => 'welcome', 'vars' => ['product' => self::service_name()]]));
        }
        $rcmail->output->set_env('synapse_ip', rcube_utils::remote_ip());

        if ($rcmail->user && $rcmail->user->ID) {
            $theme = $rcmail->config->get('synapse_theme');
            if (in_array($theme, self::THEMES, true)) {
                $rcmail->output->set_env('synapse_theme', $theme);
            }
            // appearance settings: only known keys and values reach the page (ui.js whitelists them again)
            $ui = (string) $rcmail->config->get('synapse_ui', '');
            if (preg_match('/^((motion-(reduce|off)|effects-off|density-compact|text-(small|large|larger)|contrast-more|links-underline|open-(split|window))(\.|$))*$/', $ui)) {
                $rcmail->output->set_env('synapse_ui', $ui);
            }
            // look chooser (Lumen or Cyber) in the mail view: once for a new account and once after every update
            // (synapse_look_seen holds the version it was last shown for); read from the account's own prefs, so an
            // admin default does not count
            $own = (array) $rcmail->user->get_prefs();
            if ($rcmail->task === 'mail' && (string) ($own['synapse_look_seen'] ?? '') !== self::VERSION) {
                $rcmail->output->set_env('synapse_look_wizard', true);
            }
            if ($prompt = $this->prompt_state()) {
                $rcmail->output->set_env('synapse_pin_prompt', $prompt);
            }
            if ($rcmail->output->type === 'html') {
                synapse_background::page($rcmail);
            }
        }
    }

    /** Mail service name on the login page: admin panel setting, else the installer's, else the host name */
    public static function service_name()
    {
        $name = self::setting('service_name') ?? rcube::get_instance()->config->get('synapse_service_name');

        return (string) ($name ?: strtoupper(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? 'SynapseMail')));
    }

    /** Page titles read "SynapseMail - Inbox" instead of core's "SynapseMail :: Inbox" */
    public function render_title($args)
    {
        $args['content'] = preg_replace('#(<title>[^<]*?) :: #', '$1 - ', $args['content'], 1);
        // the sign-in page shown after a session ended in this request (the task became "login" after init): the
        // same "Welcome to <mail service name>" title as every other sign-in page
        $rc = rcmail::get_instance();
        if ($rc->task === 'login') {
            $default = rcube::Q($rc->gettext(['name' => 'welcome', 'vars' => ['product' => (string) $rc->config->get('product_name')]]));
            $want = rcube::Q($rc->gettext(['name' => 'welcome', 'vars' => ['product' => self::service_name()]]));
            $args['content'] = preg_replace_callback('#<title>[^<]*</title>#', static function ($m) use ($default, $want) {
                // only a title that still has the product name, never one that already has the service name
                return strpos($m[0], $want . '</title>') === false ? str_replace($default . '</title>', $want . '</title>', $m[0]) : $m[0];
            }, $args['content'], 1);
        }

        return $args;
    }

    public function service_name_html()
    {
        return rcube::Q(self::service_name());
    }

    /* ---------------- sessions ---------------- */
    // note: core merges stored session data on write, so keys are cleared with null (unset() would come back)

    /**
     * Runs before core validates the session (index.php): remembered sessions get the long lifetime,
     * everything else the short idle timeout.
     */
    private function init_session_lifetime($rcmail)
    {
        if (empty($rcmail->session)) {
            return;
        }

        $until = (int) ($_SESSION['synapse_remember'] ?? 0);

        if ($until > time()) {
            $rcmail->session->set_lifetime(self::REMEMBER_SECONDS);
            // sliding window: every use renews the 15 days (written at most hourly)
            if ($until < time() + self::REMEMBER_SECONDS - 3600) {
                $_SESSION['synapse_remember'] = time() + self::REMEMBER_SECONDS;
            }
        } else {
            if (isset($_SESSION['synapse_remember'])) {
                $_SESSION['synapse_remember'] = null;
            }
            $rcmail->session->set_lifetime(self::IDLE_SECONDS);
        }

        // core always sends browser-session cookies; re-issue them as persistent ones for remembered logins
        header_register_callback(static function () {
            $until = (int) ($_SESSION['synapse_remember'] ?? 0);
            if ($until > time() && session_id() !== '') {
                rcube_utils::setcookie(session_name(), session_id(), $until);
                if (!empty($_COOKIE['roundcube_sessauth'])) {
                    rcube_utils::setcookie('roundcube_sessauth', $_COOKIE['roundcube_sessauth'], $until);
                }
            }
        });
    }

    public function login_after($args)
    {
        $rcmail = rcmail::get_instance();
        if ($this->rl_login_taken) {
            $this->rl_settle($this->rl_login_taken, true);
            $this->rl_login_taken = null;
        }
        $this->rl_clear('uip', mb_strtolower((string) $rcmail->get_user_name()) . '|' . rcube_utils::remote_addr());
        $_SESSION['synapse_label'] = synapse_devices::label($_SERVER['HTTP_USER_AGENT'] ?? '');
        $_SESSION['synapse_seen'] = time();
        self::event('signin', 'signed in with the password (' . $_SESSION['synapse_label'] . ')');

        if (rcube_utils::get_input_string('_remember', rcube_utils::INPUT_POST) === '1') {
            $_SESSION['synapse_remember'] = time() + self::REMEMBER_SECONDS;
            // the auth cookie is bound to the lifetime time slot: re-issue it for the long lifetime
            $rcmail->session->set_lifetime(self::REMEMBER_SECONDS);
            $rcmail->session->set_auth_cookie();
        }

        $_SESSION['synapse_pin_state'] = null; $_SESSION['synapse_pin_tries'] = null;

        if ($this->locked_until() > time()) {
            $_SESSION['synapse_pin_state'] = 'locked';
        } elseif ($pin = $this->pin()) {
            if ($pin['interval'] !== 'login' && $this->device_verified_within((int) $pin['interval'] * 86400)) {
                $_SESSION['synapse_pin_ok_at'] = time();
            } else {
                $_SESSION['synapse_pin_state'] = 'pending';
                $_SESSION['synapse_pin_tries'] = 0;
            }
        }

        // authenticator code before the passcode; under a "required" policy, enrolment before anything else
        $_SESSION['synapse_otp_state'] = null; $_SESSION['synapse_otp_tries'] = 0;
        $policy = $this->otp_policy();
        if (($_SESSION['synapse_pin_state'] ?? null) !== 'locked' && $policy !== 'off') {
            if ($this->otp()) {
                $_SESSION['synapse_otp_state'] = 'pending';
            } elseif ($this->otp_unmoved()) {
                // a 3.5 record the database update has not moved yet: the code step stays, and refuses (review P1)
                $_SESSION['synapse_otp_state'] = 'pending';
            } elseif ($policy === 'required') {
                $_SESSION['synapse_otp_state'] = 'enroll';
            }
        }

        return $args;
    }

    /**
     * Passcode gate: while a passcode is pending (or the account is locked) every request is routed to the gate.
     */
    public function startup($args)
    {
        $rcmail = rcmail::get_instance();

        // logout ends the session before any action runs; the login task only signs in or shows the form
        if (empty($_SESSION['user_id']) || $args['task'] === 'logout' || ($args['task'] === 'login' && in_array($args['action'], ['', 'login'], true))) {
            return $args;
        }
        // any other action under _task=login would skip core's auth cookie check and this gate
        if ($args['task'] === 'login') {
            $args['task'] = 'mail';
        }
        // last activity for Settings > Security > sessions (written at most once a minute)
        if ((int) ($_SESSION['synapse_seen'] ?? 0) < time() - 60) {
            $_SESSION['synapse_seen'] = time();
        }
        // a session from before the cipher change (3.6) or with a damaged password: sign in again, cleanly, instead
        // of failing at the mail server
        if (!empty($_SESSION['password']) && $rcmail->decrypt((string) $_SESSION['password']) === false) {
            $rcmail->kill_session();

            return $args;
        }

        // password change (password plugin): limit attempts per account and log them
        if ($args['task'] === 'settings' && $args['action'] === 'plugin.password-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $user = mb_strtolower((string) $rcmail->get_user_name());
            if ($wait = $this->rl_blocked(['pwuser' => $user])) {
                self::security_log('password change refused (rate limit) for ' . $user);
                $rcmail->output->show_message($this->gettext(['name' => 'pwratelimit', 'vars' => ['n' => max(1, (int) ceil($wait / 60))]]), 'error');
                $args['action'] = 'plugin.password';
            } else {
                $this->rl_fail(['pwuser' => $user]);
                self::security_log('password change attempt for ' . $user);
            }
        }

        // long-lived (remembered) sessions re-verify after the chosen interval
        $pin = $this->pin();
        if (empty($_SESSION['synapse_pin_state']) && $pin && $pin['interval'] !== 'login'
            && (int) ($_SESSION['synapse_pin_ok_at'] ?? 0) < time() - (int) $pin['interval'] * 86400
        ) {
            $_SESSION['synapse_pin_state'] = 'pending';
            $_SESSION['synapse_pin_tries'] = 0;
        }

        if ((empty($_SESSION['synapse_pin_state']) && empty($_SESSION['synapse_otp_state'])) || in_array($args['action'], self::GATE_ACTIONS)) {
            return $args;
        }

        if (!empty($rcmail->output->ajax_call)) {
            $rcmail->output->redirect(['_task' => 'mail', '_action' => 'plugin.synapse-gate']);
            exit;
        }

        $args['task'] = 'mail';
        $args['action'] = 'plugin.synapse-gate';

        return $args;
    }

    /* ---------------- gate (login page in "passcode" mode) ---------------- */

    public function action_gate()
    {
        $rcmail = rcmail::get_instance();

        if (empty($_SESSION['synapse_pin_state']) && empty($_SESSION['synapse_otp_state'])) {
            $rcmail->output->redirect(['_task' => 'mail']);
        }

        $rcmail->output->set_env('task', 'login');
        $rcmail->output->set_env('synapse_gate', $this->gate_info() + ['token' => $rcmail->get_request_token()]);
        $rcmail->output->set_pagetitle($this->gettext('securitycheck'));
        $rcmail->output->send('login');
    }

    public function action_pin_status()
    {
        $this->json($this->gate_info() + ['token' => rcmail::get_instance()->get_request_token()]);
    }

    public function action_pin_verify()
    {
        $rcmail = rcmail::get_instance();
        $this->require_post();

        if (($_SESSION['synapse_pin_state'] ?? null) !== 'pending' || !($pin = $this->pin())) {
            $this->json(['ok' => empty($_SESSION['synapse_pin_state']), 'state' => $_SESSION['synapse_pin_state'] ?? null]);
        }
        // an enrolled authenticator is checked first: the passcode cannot be tried (or locked) before it
        if (!synapse_gate::pin_step($_SESSION['synapse_pin_state'], $_SESSION['synapse_otp_state'] ?? null)) {
            $this->json(['ok' => false, 'next' => $this->next_gate(), 'message' => $this->gettext('finishsignin')], 403);
        }

        // attempts are taken before the check (network and account), so parallel requests get no extra guesses
        $ip = ['pinip' => rcube_utils::remote_addr()];
        if ($this->rl_take($ip)) {
            $rcmail->kill_session();
            $this->json(['ok' => false, 'signedout' => true, 'message' => $this->gettext('pin_netlimit')]);
        }
        if (!$this->take_attempt('synapse_pin_fails')) {
            $this->rl_settle($ip, true);
            $rcmail->kill_session();
            $this->json(['ok' => false, 'signedout' => true, 'locked_until' => $this->locked_until() ?: null, 'message' => $this->gettext('pin_locked')]);
        }

        $code = rcube_utils::get_input_string('_pin', rcube_utils::INPUT_POST);

        if (preg_match('/^\d{4,6}$/', $code) && password_verify($code, $pin['hash'])) {
            $this->rl_settle($ip, true);
            $_SESSION['synapse_pin_state'] = null; $_SESSION['synapse_pin_tries'] = null;
            $_SESSION['synapse_pin_ok_at'] = time();
            $this->save_prefs(['synapse_pin_fails' => 0]);
            if ($pin['interval'] !== 'login') {
                $this->set_device_cookie((int) $pin['interval'] * 86400);
            }
            $this->json(['ok' => true, 'next' => $this->gate_step_done()]);
        }

        $this->rl_settle($ip, false);
        $tries = ++$_SESSION['synapse_pin_tries'];
        // too many wrong codes on this account (across sign-ins): temporary lock
        $lock = $this->lock_if_full('synapse_pin_fails');

        if ($lock || $tries >= self::PIN_TRIES_PER_SESSION) {
            $rcmail->kill_session();
            $this->json(['ok' => false, 'signedout' => true, 'locked_until' => $lock ?: null,
                'message' => $lock ? $this->gettext('pin_locked') : $this->gettext('pin_signin')]);
        }

        $this->json(['ok' => false, 'left' => self::PIN_TRIES_PER_SESSION - $tries, 'message' => $this->gettext('pin_wrong')]);
    }

    public function action_pin_forgot()
    {
        $rcmail = rcmail::get_instance();
        $this->require_post();
        $pin = $this->pin();

        // only as the passcode step itself: never while an enrolled authenticator is still owed
        if (!$pin || !synapse_gate::pin_step($_SESSION['synapse_pin_state'] ?? null, $_SESSION['synapse_otp_state'] ?? null)) {
            $this->json(['ok' => false, 'message' => $this->gettext('finishsignin')], 403);
        }

        if (rcube_utils::get_input_string('_do', rcube_utils::INPUT_POST) !== 'erase') {
            $this->json(['ok' => true, 'hint' => $pin['hint']]);
        }

        // erase the passcode; the account stays locked for 24h, then the user can sign in and set a new one
        $until = time() + self::PIN_FORGOT_LOCK_SECONDS;
        $this->save_prefs(['synapse_pin' => null, 'synapse_pin_fails' => 0, 'synapse_pin_lock' => $until,
            'synapse_pin_prompt' => ['skips' => 0, 'next' => $until, 'off' => false]]);
        synapse_devices::remove($rcmail->get_dbh(), $rcmail->user->ID); // no device skips the next passcode
        $rcmail->kill_session();
        $this->json(['ok' => true, 'signedout' => true, 'locked_until' => $until]);
    }

    /* ---------------- settings: Security ---------------- */

    public function action_security()
    {
        $rcmail = rcmail::get_instance();
        $pin = $this->pin();

        $rcmail->output->set_env('synapse_security', [
            'has_pin' => (bool) $pin,
            'len' => $pin['len'] ?? 6,
            'hint' => $pin['hint'] ?? '',
            'interval' => $pin['interval'] ?? 'login',
            'set_at' => $pin['set_at'] ?? null,
            'remembered_until' => $_SESSION['synapse_remember'] ?? null,
            'devices' => synapse_devices::rows($rcmail->get_dbh(), $rcmail->user->ID),
            // sessions can only be listed and ended when they are kept in the database (session_storage 'db')
            'sessions' => $rcmail->config->get('session_storage', 'db') === 'db' ? synapse_devices::user_sessions($rcmail->get_dbh(), $rcmail->user->ID, session_id()) : null,
            'remember_days' => self::REMEMBER_SECONDS / 86400,
            'stepup_until' => synapse_gate::stepup_valid($_SESSION['synapse_stepup_until'] ?? 0, time()) ? (int) $_SESSION['synapse_stepup_until'] : 0,
            'otp' => [
                'policy' => $this->otp_policy(),
                'enabled' => (bool) ($otp = $this->otp()),
                'enabled_at' => $otp['enabled_at'] ?? null,
                'recovery_left' => $otp ? count((array) $otp['recovery']) : 0,
            ],
        ]);
        $rcmail->output->add_handlers([
            'plugin.pagetitle' => static function () { return rcmail::get_instance()->gettext('security', 'synapse_core'); },
            'plugin.body' => static function () { return '<div id="securityApp" class="security-app"></div>'; },
        ]);
        $rcmail->output->set_pagetitle($this->gettext('security'));
        $rcmail->output->send('plugin');
    }

    /** The Lumen design is in use: the account's theme, else (also before sign-in) the browser's theme cookie. */
    public static function lumen_active($rcmail): bool
    {
        // as ui.js decides: the account's theme (or the admin default), else the browser's last theme
        $theme = $rcmail->user && $rcmail->user->ID ? $rcmail->config->get('synapse_theme') : '';
        if (!is_string($theme) || !in_array($theme, self::THEMES, true)) {
            $theme = (string) ($_COOKIE['synapsemail_theme2'] ?? '');
        }

        return in_array($theme, synapse_look::LUMEN, true);
    }

    /** Settings > Appearance: design, style, animations and display options (the page is built by ui.js, saved with save_pref) */
    public function action_appearance()
    {
        $rcmail = rcmail::get_instance();
        $rcmail->output->add_handlers([
            'plugin.pagetitle' => static function () { return rcmail::get_instance()->gettext('appearance', 'synapse_core'); },
            'plugin.body' => static function () { return '<div id="appearanceApp" class="appearance-app"></div>'; },
        ]);
        $rcmail->output->set_pagetitle($this->gettext('appearance'));
        $rcmail->output->send('plugin');
    }

    public function action_pin_save()
    {
        $this->require_post();
        $current = $this->pin();
        $code = (string) rcube_utils::get_input_string('_pin', rcube_utils::INPUT_POST);
        $len = (int) rcube_utils::get_input_string('_len', rcube_utils::INPUT_POST);
        $hint = trim((string) rcube_utils::get_input_string('_hint', rcube_utils::INPUT_POST));
        $interval = (string) rcube_utils::get_input_string('_interval', rcube_utils::INPUT_POST);

        // changing an existing passcode (or only its settings) needs the current one; a first one a fresh step-up
        if ($current && !$this->current_pin_ok($current)) {
            $this->json(['ok' => false, 'message' => $this->gettext('pin_current')]);
        }
        if (!$current) {
            $this->require_stepup();
        }
        if (!in_array($interval, self::PIN_INTERVALS, true)) {
            $this->json(['ok' => false, 'message' => $this->gettext('pin_interval')]);
        }
        if ($code === '' && $current) {
            $new = ['hash' => $current['hash'], 'len' => $current['len']];
        } elseif (in_array($len, [4, 6], true) && preg_match('/^\d{' . $len . '}$/', $code)) {
            $new = ['hash' => password_hash($code, \PASSWORD_DEFAULT), 'len' => $len];
        } else {
            $this->json(['ok' => false, 'message' => $this->gettext('pin_digits')]);
        }
        if ($hint === '' || mb_strlen($hint) > 120) {
            $this->json(['ok' => false, 'message' => $this->gettext('pin_hint')]);
        }
        if ($code !== '' && strpos($hint, $code) !== false) {
            $this->json(['ok' => false, 'message' => $this->gettext('pin_hintcode')]);
        }

        $this->save_prefs(['synapse_pin' => $new + ['hint' => $hint, 'interval' => $interval, 'set_at' => time()], 'synapse_pin_fails' => 0]);
        if ($code !== '') {
            // a new passcode: no device skips it with the old one's trust
            synapse_devices::remove(rcmail::get_instance()->get_dbh(), rcmail::get_instance()->user->ID);
        }
        $_SESSION['synapse_pin_ok_at'] = time();
        if ($interval !== 'login') {
            $this->set_device_cookie((int) $interval * 86400);
        }
        self::event('passcode', $code !== '' ? 'passcode set' : 'passcode settings changed');
        $this->json(['ok' => true]);
    }

    public function action_pin_remove()
    {
        $this->require_post();
        $current = $this->pin();
        if (!$current || !$this->current_pin_ok($current)) {
            $this->json(['ok' => false, 'message' => $this->gettext('pin_current')]);
        }
        $this->save_prefs(['synapse_pin' => null, 'synapse_pin_prompt' => ['skips' => 0, 'next' => time() + self::PROMPT_EVERY_SECONDS, 'off' => false]]);
        synapse_devices::remove(rcmail::get_instance()->get_dbh(), rcmail::get_instance()->user->ID);
        self::event('passcode', 'passcode removed');
        $this->json(['ok' => true]);
    }

    /** Settings: sign out one other session (_id), or every session but this one (_others=1) (CORE-011) */
    public function action_session_end()
    {
        $this->require_post();
        $rcmail = rcmail::get_instance();
        $db = $rcmail->get_dbh();
        $uid = $rcmail->user->ID;
        $others = rcube_utils::get_input_string('_others', rcube_utils::INPUT_POST) === '1';
        if ($others) {
            $this->require_stepup(); // a stolen session must not sign the owner out everywhere (A7)
        }
        $n = $others
            ? synapse_devices::end_sessions($db, $uid, session_id())
            : synapse_devices::end_session($db, $uid, rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST), session_id());
        self::security_log("sessions: {$n} signed out by " . $rcmail->get_user_name(), 'device');
        $this->json(['ok' => true, 'ended' => $n, 'sessions' => $rcmail->config->get('session_storage', 'db') === 'db' ? synapse_devices::user_sessions($db, $uid, session_id()) : null]);
    }

    /** Settings: remove one trusted device (_id), or all but this browser (_others=1) */
    public function action_device_remove()
    {
        $this->require_post();
        $rcmail = rcmail::get_instance();
        $db = $rcmail->get_dbh();
        $uid = $rcmail->user->ID;
        if (rcube_utils::get_input_string('_others', rcube_utils::INPUT_POST) === '1') {
            $n = synapse_devices::remove($db, $uid, null, synapse_devices::current($db, $uid));
        } else {
            $n = synapse_devices::remove($db, $uid, rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST));
        }
        self::security_log("devices: {$n} removed by " . $rcmail->get_user_name());
        $this->json(['ok' => true, 'removed' => $n, 'devices' => synapse_devices::rows($db, $uid)]);
    }

    /** Settings: the current passcode (_current), counted like gate attempts so it cannot be guessed here instead */
    private function current_pin_ok(array $pin)
    {
        $rcmail = rcmail::get_instance();
        $ip = ['pinip' => rcube_utils::remote_addr()];
        if ($this->rl_take($ip)) {
            $this->json(['ok' => false, 'message' => $this->gettext('pin_netlimit')]);
        }
        if (!$this->take_attempt('synapse_pin_fails')) {
            $this->rl_settle($ip, true);
            $rcmail->kill_session();
            $this->json(['ok' => false, 'signedout' => true, 'locked_until' => $this->locked_until() ?: null, 'message' => $this->gettext('pin_locked')]);
        }
        if (password_verify((string) rcube_utils::get_input_string('_current', rcube_utils::INPUT_POST), $pin['hash'])) {
            $this->rl_settle($ip, true);
            $this->give_back_attempt('synapse_pin_fails');

            return true;
        }

        $this->rl_settle($ip, false);
        if (!($until = $this->lock_if_full('synapse_pin_fails'))) {
            return false;
        }
        $this->security_log('passcode locked after wrong current passcodes in Settings for ' . $rcmail->get_user_name());
        $rcmail->kill_session();
        $this->json(['ok' => false, 'signedout' => true, 'locked_until' => $until, 'message' => $this->gettext('pin_locked')]);
    }

    /* ---------------- recommendation widget ---------------- */

    private function prompt_state()
    {
        if ($this->pin() || $this->locked_until() > time()) {
            return null;
        }
        $p = (array) rcmail::get_instance()->config->get('synapse_pin_prompt', []);
        if (!empty($p['off']) || (int) ($p['next'] ?? 0) > time()) {
            return null;
        }
        $skips = (int) ($p['skips'] ?? 0);

        return ['skips' => $skips, 'last' => $skips >= self::PROMPT_MAX_SKIPS - 1];
    }

    public function action_pin_prompt()
    {
        $this->require_post();
        $p = (array) rcmail::get_instance()->config->get('synapse_pin_prompt', []);
        $skips = (int) ($p['skips'] ?? 0) + 1;
        $this->save_prefs(['synapse_pin_prompt' => ['skips' => $skips, 'next' => time() + self::PROMPT_EVERY_SECONDS, 'off' => $skips >= self::PROMPT_MAX_SKIPS]]);
        $this->json(['ok' => true, 'off' => $skips >= self::PROMPT_MAX_SKIPS]);
    }

    /* ---------------- helpers ---------------- */

    private function pin()
    {
        $pin = rcmail::get_instance()->config->get('synapse_pin');

        return is_array($pin) && !empty($pin['hash']) ? $pin + ['interval' => 'login', 'len' => 6, 'hint' => ''] : null;
    }

    private function locked_until()
    {
        return (int) rcmail::get_instance()->config->get('synapse_pin_lock', 0);
    }

    /**
     * What the session still owes, in order: account lock, authenticator enrolment / code, passcode.
     * factor: 'pin' | 'otp' | 'enroll'
     */
    private function gate_info()
    {
        $pin_state = $_SESSION['synapse_pin_state'] ?? null;
        $otp_state = $_SESSION['synapse_otp_state'] ?? null;
        $pin = $this->pin();

        $factor = synapse_gate::next_factor($pin_state, $otp_state);
        if ($factor === 'otp' || $factor === 'enroll') {
            return [
                'state' => 'pending',
                'factor' => $factor,
                'len' => synapse_totp::DIGITS,
                'locked_until' => null,
                'tries_left' => self::OTP_TRIES_PER_SESSION - (int) ($_SESSION['synapse_otp_tries'] ?? 0),
            ];
        }

        return [
            'state' => $pin_state,
            'factor' => 'pin',
            'len' => (int) ($pin['len'] ?? 6),
            'locked_until' => $pin_state == 'locked' ? $this->locked_until() : null,
            'tries_left' => self::PIN_TRIES_PER_SESSION - (int) ($_SESSION['synapse_pin_tries'] ?? 0),
        ];
    }

    /** gate info for the next step, or null when the session is fully unlocked */
    private function next_gate()
    {
        $info = $this->gate_info();

        return $info['state'] ? $info + ['token' => rcmail::get_instance()->get_request_token()] : null;
    }

    /**
     * After a gate step succeeded: the next step, or null when the gate is fully passed. Then the session gets a new
     * id (the old one, known before the gate, stops working) and a new auth cookie.
     */
    private function gate_step_done()
    {
        $next = $this->next_gate();
        if (!$next) {
            $rcmail = rcmail::get_instance();
            $rcmail->session->regenerate_id(true);
            $rcmail->session->set_auth_cookie();
        }

        return $next;
    }

    /* ---------------- step-up: confirm it's you before changing a sign-in factor ---------------- */

    /** Stops the request unless the session confirmed the password or an authenticator code a moment ago */
    private function require_stepup()
    {
        if (!synapse_gate::stepup_valid($_SESSION['synapse_stepup_until'] ?? 0, time())) {
            $this->json(['ok' => false, 'stepup' => true, 'message' => $this->gettext('stepup_needed')]);
        }
    }

    /**
     * Settings: _secret is the mailbox password this session signed in with, or (when 2FA is on) a current
     * authenticator code. Opens a short window for setting a first passcode or enrolling an authenticator.
     */
    public function action_stepup()
    {
        $rcmail = rcmail::get_instance();
        $this->require_post();
        if (!empty($_SESSION['synapse_otp_state']) || !empty($_SESSION['synapse_pin_state'])) {
            $this->json(['ok' => false, 'message' => $this->gettext('finishsignin')], 403);
        }
        $user = mb_strtolower((string) $rcmail->get_user_name());
        $keys = ['stepup' => $user];
        if ($wait = $this->rl_take($keys)) {
            $this->json(['ok' => false, 'message' => $this->gettext(['name' => 'stepup_limit', 'vars' => ['n' => max(1, (int) ceil($wait / 60))]])]);
        }

        $given = (string) rcube_utils::get_input_string('_secret', rcube_utils::INPUT_POST, true);
        $ok = synapse_gate::password_matches($rcmail->decrypt((string) ($_SESSION['password'] ?? '')), $given);
        if (!$ok && $this->otp() && preg_match('/^\d{3}\s?\d{3}$/', trim($given))) {
            // a time step is used up atomically, like at sign-in
            $used = false;
            $ok = $this->otp_consume($given, $used) !== null;
        }
        $this->rl_settle($keys, $ok);
        if (!$ok) {
            $this->security_log('security change not confirmed (wrong password or code) for ' . $user);
            $this->json(['ok' => false, 'message' => $this->gettext('stepup_wrong')]);
        }

        $_SESSION['synapse_stepup_until'] = time() + synapse_gate::STEPUP_SECONDS;
        $this->json(['ok' => true, 'until' => $_SESSION['synapse_stepup_until']]);
    }

    /** Save security preferences, merged into the stored ones as one compare-and-swap (no lost parallel writes) */
    private function save_prefs(array $prefs)
    {
        return $this->update_prefs(static function () use ($prefs) { return $prefs; }) !== null;
    }

    /**
     * Read-modify-write of the user's preferences without races: $change gets the stored preferences and returns
     * the keys to set (null removes one), or null to change nothing. Returns the changes, or null.
     */
    public function update_prefs(callable $change)
    {
        $rcmail = rcmail::get_instance();
        $db = $rcmail->get_dbh();
        $result = synapse_atomic::prefs($db, $db->table_name('users', true), $rcmail->user->ID, $change);
        if (!$result) {
            return null;
        }
        [$changes, $serialized] = $result;
        // this request continues with the new state (rcube_user rebuilds its cache from data)
        $rcmail->user->data['preferences'] = $serialized;
        $rcmail->user->prefs = null;
        foreach ($changes as $k => $v) {
            $rcmail->config->set($k, $v);
        }

        return $changes;
    }

    /**
     * Account-wide attempt for a passcode or authenticator code, taken before the check: refused while the account
     * is locked or while parallel requests already hold every attempt left before the lock.
     */
    private function take_attempt($counter)
    {
        $limit = $counter === 'synapse_otp_fails' ? self::OTP_FAILS_BEFORE_LOCK : self::PIN_FAILS_BEFORE_LOCK;

        return $this->update_prefs(static function (array $p) use ($counter, $limit) {
            if ((int) ($p['synapse_pin_lock'] ?? 0) > time() || (int) ($p[$counter] ?? 0) >= $limit) {
                return null;
            }

            return [$counter => (int) ($p[$counter] ?? 0) + 1];
        }) !== null;
    }

    /** After a correct code: the attempt taken for it no longer counts */
    private function give_back_attempt($counter)
    {
        $this->update_prefs(static function (array $p) use ($counter) {
            return (int) ($p[$counter] ?? 0) > 0 ? [$counter => (int) $p[$counter] - 1] : [];
        });
    }

    /** After a wrong code (the attempt is already counted): lock the account when the counter reached the limit */
    private function lock_if_full($counter)
    {
        $limit = $counter === 'synapse_otp_fails' ? self::OTP_FAILS_BEFORE_LOCK : self::PIN_FAILS_BEFORE_LOCK;
        $changes = $this->update_prefs(static function (array $p) use ($counter, $limit) {
            return (int) ($p[$counter] ?? 0) >= $limit ? [$counter => 0, 'synapse_pin_lock' => time() + self::PIN_FAIL_LOCK_SECONDS] : [];
        });

        return (int) ($changes['synapse_pin_lock'] ?? 0);
    }

    /** This browser passed the passcode: a trusted device (listed in Settings > Security) for $ttl seconds */
    private function set_device_cookie($ttl)
    {
        $rcmail = rcmail::get_instance();
        synapse_devices::trust($rcmail->get_dbh(), $rcmail->user->ID, $ttl, synapse_devices::label($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }

    private function device_verified_within($seconds)
    {
        $rcmail = rcmail::get_instance();

        return synapse_devices::verified_within($rcmail->get_dbh(), $rcmail->user->ID, $seconds);
    }

    /* ---------------- authenticator (TOTP) 2FA ---------------- */

    /** Gate step: authenticator code or one-time recovery code */
    public function action_otp_verify()
    {
        $rcmail = rcmail::get_instance();
        $this->require_post();

        if (($_SESSION['synapse_otp_state'] ?? null) === 'pending' && !$this->otp() && $this->otp_unmoved()) {
            // fail closed until the database update has moved the 3.5 authenticator record (review P1)
            rcube::write_log('errors', self::log_safe('SynapseMail: 2FA sign-in refused for ' . $rcmail->get_user_name()
                . ': the database update has not moved the authenticator record yet (see Admin > Overview)'));
            $rcmail->kill_session();
            $this->json(['ok' => false, 'signedout' => true, 'message' => $this->gettext('otp_paused')]);
        }
        if (($_SESSION['synapse_otp_state'] ?? null) !== 'pending' || !($otp = $this->otp())) {
            $this->json(['ok' => empty($_SESSION['synapse_otp_state']), 'next' => $this->next_gate()]);
        }

        // attempts are taken before the check (network and account), so parallel requests get no extra guesses
        $ip = ['otpip' => rcube_utils::remote_addr()];
        if ($this->rl_take($ip)) {
            $rcmail->kill_session();
            $this->json(['ok' => false, 'signedout' => true, 'message' => $this->gettext('otp_netlimit')]);
        }
        if (!$this->take_attempt('synapse_otp_fails')) {
            $this->rl_settle($ip, true);
            $rcmail->kill_session();
            $this->json(['ok' => false, 'signedout' => true, 'locked_until' => $this->locked_until() ?: null, 'message' => $this->gettext('otp_locked')]);
        }

        // the code is used up in the same atomic write that accepts it: one time step or recovery code, one sign-in
        $used_recovery = false;
        $new = $this->otp_consume(rcube_utils::get_input_string('_code', rcube_utils::INPUT_POST), $used_recovery);
        if ($new) {
            $this->save_prefs(['synapse_otp_fails' => 0]);
            $this->rl_settle($ip, true);
            $_SESSION['synapse_otp_state'] = null; $_SESSION['synapse_otp_tries'] = null;
            $this->json(['ok' => true, 'recovery_used' => $used_recovery, 'recovery_left' => count($new['recovery']), 'next' => $this->gate_step_done()]);
        }

        $this->rl_settle($ip, false);
        $tries = (int) ($_SESSION['synapse_otp_tries'] ?? 0) + 1;
        $_SESSION['synapse_otp_tries'] = $tries;
        // same account lock as the passcode: many wrong codes across sign-ins lock the account for an hour
        $lock = $this->lock_if_full('synapse_otp_fails');

        if ($lock || $tries >= self::OTP_TRIES_PER_SESSION) {
            $rcmail->kill_session();
            $this->json(['ok' => false, 'signedout' => true, 'locked_until' => $lock ?: null,
                'message' => $lock ? $this->gettext('otp_locked') : $this->gettext('otp_signin')]);
        }

        $this->json(['ok' => false, 'left' => self::OTP_TRIES_PER_SESSION - $tries, 'message' => $this->gettext('otp_wrong')]);
    }

    /**
     * Turn on 2FA: _do=start returns a new secret (kept encrypted in the session until confirmed),
     * _do=confirm checks a code from the app and returns the recovery codes (shown once).
     * Works from Settings, and from the gate when the policy requires enrolment.
     */
    public function action_otp_enroll()
    {
        $rcmail = rcmail::get_instance();
        $this->require_post();
        // in the gate only as the last step (after the passcode); from Settings only after a fresh step-up
        $gate = synapse_gate::enroll_step($_SESSION['synapse_pin_state'] ?? null, $_SESSION['synapse_otp_state'] ?? null);

        if (!$gate && (!empty($_SESSION['synapse_otp_state']) || !empty($_SESSION['synapse_pin_state']))) {
            $this->json(['ok' => false, 'message' => $this->gettext('finishsignin')], 403);
        }
        if ($this->otp_policy() === 'off') {
            $this->json(['ok' => false, 'message' => $this->gettext('otp_serveroff')]);
        }
        if (!$gate && $this->otp()) {
            $this->json(['ok' => false, 'message' => $this->gettext('otp_already')]);
        }

        if (rcube_utils::get_input_string('_do', rcube_utils::INPUT_POST) === 'start') {
            if (!$gate) {
                $this->require_stepup();
            }
            $secret = synapse_totp::secret();
            $_SESSION['synapse_otp_new'] = synapse_secret::seal($secret, 'otp:' . $rcmail->user->ID);
            $this->json(['ok' => true, 'secret' => $secret, 'uri' => synapse_totp::uri('SynapseMail', (string) $rcmail->get_user_name(), $secret)]);
        }

        $ip = rcube_utils::remote_addr();
        if ($this->rl_blocked(['otpip' => $ip])) {
            $this->json(['ok' => false, 'message' => $this->gettext('otp_netlimit')]);
        }
        $enc = $_SESSION['synapse_otp_new'] ?? null;
        $secret = $enc ? synapse_secret::open($enc, 'otp:' . $rcmail->user->ID) : null;
        if (!$secret) {
            $this->json(['ok' => false, 'restart' => true, 'message' => $this->gettext('otp_expired')]);
        }
        $code = rcube_utils::get_input_string('_code', rcube_utils::INPUT_POST);
        $step = self::demo_code($code) ? intdiv(time(), 30) : synapse_totp::verify($secret, $code);
        if ($step === false) {
            $this->rl_fail(['otpip' => $ip]);
            $this->json(['ok' => false, 'message' => $this->gettext('otp_invalidtime')]);
        }

        $codes = synapse_totp::recovery_codes();
        $record = ['secret' => $enc, 'recovery' => self::hash_codes($codes), 'enabled_at' => time(), 'last_step' => $step];
        // stored only while the account has no authenticator: of two parallel confirmations exactly one enrols
        $saved = synapse_factors::create($rcmail->get_dbh(), $rcmail->user->ID, $record);
        if ($saved) {
            $this->save_prefs(['synapse_otp_fails' => 0]);
        }
        $_SESSION['synapse_otp_new'] = null;
        if (!$saved) {
            if ($gate) {
                // enrolled by a parallel request: this session now needs a code from that authenticator
                $_SESSION['synapse_otp_state'] = 'pending';
            }
            $this->json(['ok' => false, 'restart' => !$gate, 'next' => $gate ? $this->next_gate() : null, 'message' => $this->gettext('otp_already')]);
        }
        if ($gate) {
            $_SESSION['synapse_otp_state'] = null;
        }

        self::event('otp', 'authenticator 2FA turned on');
        $this->json(['ok' => true, 'codes' => $codes, 'next' => $gate ? $this->gate_step_done() : null]);
    }

    /** Settings: new set of recovery codes (needs a current authenticator or recovery code) */
    public function action_otp_recovery()
    {
        $ip = $this->otp_settings_guard();
        $used = false;
        $codes = synapse_totp::recovery_codes();
        $hashes = self::hash_codes($codes);
        // the code is checked and the new set stored in one atomic write
        if (!$this->otp_consume(rcube_utils::get_input_string('_code', rcube_utils::INPUT_POST), $used,
            static function (array $otp) use ($hashes) { return ['recovery' => $hashes] + $otp; })
        ) {
            $this->rl_settle($ip, false);
            $this->json(['ok' => false, 'message' => $this->gettext('otp_invalid')]);
        }
        $this->rl_settle($ip, true);
        self::event('otp', 'new recovery codes made');
        $this->json(['ok' => true, 'codes' => $codes]);
    }

    /** Settings: turn 2FA off (not allowed while the server requires it) */
    public function action_otp_disable()
    {
        if ($this->otp_policy() === 'required') {
            $this->require_post();
            $this->json(['ok' => false, 'message' => $this->gettext('otp_required')]);
        }
        $ip = $this->otp_settings_guard();
        $used = false;
        if (!$this->otp_consume(rcube_utils::get_input_string('_code', rcube_utils::INPUT_POST), $used,
            static function () { return false; })
        ) {
            $this->rl_settle($ip, false);
            $this->json(['ok' => false, 'message' => $this->gettext('otp_invalid')]);
        }
        $this->save_prefs(['synapse_otp_fails' => 0]);
        $this->rl_settle($ip, true);
        self::event('otp', 'authenticator 2FA turned off');
        $this->json(['ok' => true]);
    }

    private function otp_settings_guard()
    {
        $this->require_post();
        if (!empty($_SESSION['synapse_otp_state']) || !empty($_SESSION['synapse_pin_state'])) {
            $this->json(['ok' => false, 'message' => $this->gettext('finishsignin')], 403);
        }
        if (!$this->otp()) {
            $this->json(['ok' => false, 'message' => $this->gettext('otp_notenabled')]);
        }
        // one attempt taken before the code is checked; the caller settles it
        $ip = ['otpip' => rcube_utils::remote_addr()];
        if ($this->rl_take($ip)) {
            $this->json(['ok' => false, 'message' => $this->gettext('otp_netlimit')]);
        }

        return $ip;
    }

    /** Public demo only ($config['synapse_demo'], set by the demo build): the fixed code 123456 */
    private static function demo_code($code)
    {
        return self::demo_build() && preg_replace('/\s+/', '', (string) $code) === '123456';
    }

    private function otp_policy()
    {
        $policy = self::setting('2fa_policy') ?? rcmail::get_instance()->config->get('synapse_2fa_policy', 'optional');

        return in_array($policy, self::OTP_POLICIES, true) ? $policy : 'optional';
    }

    private function otp()
    {
        $rcmail = rcmail::get_instance();
        $row = $rcmail->user && $rcmail->user->ID ? synapse_factors::get($rcmail->get_dbh(), $rcmail->user->ID) : null;
        $otp = $row['data'] ?? null;

        return is_array($otp) && !empty($otp['secret']) ? $otp + ['recovery' => [], 'last_step' => 0] : null;
    }

    /**
     * True while the user's 3.5 authenticator record still sits in the preferences because schema migration 3 has
     * not run (a failed snapshot or step, or an update in progress). Sign-in then fails closed instead of skipping
     * the code (review P1).
     */
    private function otp_unmoved()
    {
        if ((int) self::setting('schema_version') >= 3) {
            return false;
        }
        $rcmail = rcmail::get_instance();
        $prefs = $rcmail->user && $rcmail->user->ID ? (array) $rcmail->user->get_prefs() : [];

        return is_array($prefs['synapse_otp'] ?? null) && !empty($prefs['synapse_otp']['secret']);
    }

    private static function hash_codes(array $codes)
    {
        return array_map(static function ($c) { return password_hash($c, PASSWORD_DEFAULT); }, $codes);
    }

    /**
     * Accept an authenticator or recovery code and use it up in one compare-and-swap on the factor row: the code is
     * checked against the stored record, and two parallel requests with one code cannot both win.
     * $then(updated record) returns the record to store (default: the updated record), or false to remove 2FA.
     * Returns the accepted record, or null.
     */
    private function otp_consume($code, &$used_recovery, ?callable $then = null)
    {
        $rcmail = rcmail::get_instance();
        $accepted = null;
        $used = false;
        $saved = synapse_factors::change($rcmail->get_dbh(), $rcmail->user->ID, function (array $otp) use ($code, $then, &$accepted, &$used) {
            $used = false;
            $accepted = null;
            if (empty($otp['secret']) || !($new = $this->otp_check($otp + ['recovery' => [], 'last_step' => 0], $code, $used))) {
                return null;
            }
            $accepted = $new;

            return $then ? $then($new) : $new;
        });
        $used_recovery = $saved !== null && $used;

        return $saved !== null ? $accepted : null;
    }

    /**
     * Check an authenticator code (refusing re-use of an already accepted time step) or a recovery code
     * (consumed on use). Returns the updated record to save, or null.
     */
    private function otp_check(array $otp, $code, &$used_recovery)
    {
        $code = strtoupper(trim((string) $code));
        if (self::demo_code($code)) {
            return $otp;
        }

        if (preg_match('/^\d{3}\s?\d{3}$/', $code)) {
            $secret = synapse_secret::open($otp['secret'], 'otp:' . rcmail::get_instance()->user->ID);
            $step = $secret ? synapse_totp::verify($secret, $code) : false;
            if ($step === false || $step <= (int) $otp['last_step']) {
                return null;
            }
            $otp['last_step'] = $step;

            return $otp;
        }

        $plain = preg_replace('/[^A-Z0-9]/', '', $code);
        if (strlen($plain) !== 8) {
            return null;
        }
        $plain = substr($plain, 0, 4) . '-' . substr($plain, 4);
        foreach ((array) $otp['recovery'] as $i => $hash) {
            if (password_verify($plain, $hash)) {
                unset($otp['recovery'][$i]);
                $otp['recovery'] = array_values($otp['recovery']);
                $used_recovery = true;

                return $otp;
            }
        }

        return null;
    }

    /* ---------------- security headers ---------------- */

    /**
     * Lock the app to its own origin. Roundcube core needs inline scripts, inline event handlers and eval()
     * (server responses carry JS commands), so script-src keeps 'unsafe-inline' 'unsafe-eval'; everything
     * else allows only this origin. Remote images stay possible (https:) because users may allow them in mail.
     * No HSTS here: in the shared edition the host name is the customer's website, not ours to pin.
     */
    private function security_headers()
    {
        if (headers_sent() || PHP_SAPI === 'cli') {
            return;
        }

        header('Content-Security-Policy: ' . implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob: https:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "media-src 'self' data: blob:",
            "frame-src 'self' blob: data:",
            "worker-src 'self' blob:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]));
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        header('Cross-Origin-Opener-Policy: same-origin');
    }

    /* ---------------- sign-in rate limiting ---------------- */

    /** After a successful password change: new session id (the old one was issued under the old password) */
    public function password_changed($args)
    {
        $rcmail = rcmail::get_instance();
        $rcmail->session->regenerate_id(false);
        $rcmail->session->set_auth_cookie();
        // whoever knew the old password keeps nothing: other sessions end, other devices ask for the passcode again
        $db = $rcmail->get_dbh();
        $uid = $rcmail->user->ID;
        $devices = synapse_devices::remove($db, $uid, null, synapse_devices::current($db, $uid));
        $sessions = synapse_devices::end_sessions($db, $uid, session_id());
        self::security_log('password changed for ' . $rcmail->get_user_name() . " ({$sessions} other sessions ended, {$devices} devices removed)");

        return $args;
    }

    /**
     * Core saves the whole preferences row from the copy it read when the request started. SynapseMail's own state
     * is taken fresh from the database here, so an ordinary Settings save does not bring back older counters or
     * passcode settings; the 2FA record lives in synapse_factors and never goes back into the preferences (until
     * migration 3 has moved it, the 3.5 record is kept as it is).
     */
    public function preferences_update($args)
    {
        $db = rcmail::get_instance()->get_dbh();
        $res = $db->query('SELECT `preferences` FROM ' . $db->table_name('users', true) . ' WHERE `user_id` = ?', (int) $args['userid']);
        $row = $res ? $db->fetch_assoc($res) : false;
        $fresh = $row ? @unserialize((string) $row['preferences'], ['allowed_classes' => false]) : null;
        if (is_array($fresh)) {
            foreach (array_keys($args['old']) as $k) {
                if (strpos((string) $k, 'synapse_') === 0 && !array_key_exists($k, $fresh)) {
                    unset($args['old'][$k]);
                }
            }
            foreach ($fresh as $k => $v) {
                if (strpos((string) $k, 'synapse_') === 0) {
                    $args['old'][$k] = $v;
                }
            }
        }
        // the 3.5 record leaves the preferences only once migration 3 has moved it to synapse_factors (review P1)
        if ((int) self::setting('schema_version') >= 3) {
            unset($args['old']['synapse_otp'], $args['prefs']['synapse_otp']);
        }

        return $args;
    }

    /** Required plugins that are not loaded (CORE-019); a typo or a missing folder must not silently drop a control */
    public static function missing_plugins()
    {
        $rc = rcube::get_instance();
        $missing = [];
        foreach ((array) $rc->config->get('synapse_plugins_required', []) as $name) {
            if (is_string($name) && $name !== '' && (!isset($rc->plugins) || !$rc->plugins->get_plugin($name))) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /** For the admin panel (no plugins loaded there): required plugins whose folder is missing */
    public static function missing_plugins_on_disk()
    {
        $missing = [];
        foreach ((array) rcube::get_instance()->config->get('synapse_plugins_required', []) as $name) {
            if (is_string($name) && (!preg_match('/^[a-z0-9_]{1,64}$/', $name) || !is_file(INSTALL_PATH . "plugins/$name/$name.php"))) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /** Sign-in: one attempt is taken on every limit before core checks the password (no extra parallel guesses) */
    public function authenticate($args)
    {
        if ($missing = self::missing_plugins()) {
            // fail closed: nobody signs in while a required plugin is missing
            rcube::write_log('errors', self::log_safe('SynapseMail: sign-in refused, required plugin not loaded: ' . implode(', ', $missing)));
            $args['abort'] = true;
            $args['error'] = rcmail::ERROR_INVALID_REQUEST;

            return $args;
        }
        $keys = $this->rl_login_keys($args['user'] ?? '');
        if ($this->rl_take($keys)) {
            $args['abort'] = true;
            $args['error'] = rcmail::ERROR_RATE_LIMIT;
        } else {
            $this->rl_login_taken = $keys;
        }

        return $args;
    }

    public function login_failed($args)
    {
        // only real credential failures count (not CSRF/cookie problems); refused requests took nothing
        if ($this->rl_login_taken) {
            $this->rl_settle($this->rl_login_taken, in_array($args['code'], [rcmail::ERROR_INVALID_REQUEST, rcmail::ERROR_COOKIES_DISABLED], true));
            $this->rl_login_taken = null;
        }
        // a refused (rate-limited) attempt is not an event: a script cannot fill the table that way (review E1)
        if (!in_array($args['code'] ?? null, [rcmail::ERROR_INVALID_REQUEST, rcmail::ERROR_COOKIES_DISABLED, rcmail::ERROR_RATE_LIMIT], true)) {
            self::event('signin_failed', 'sign-in failed for ' . mb_substr((string) ($args['user'] ?? ''), 0, 120), 0);
        }

        return $args;
    }

    private function rl_login_keys($user)
    {
        $user = mb_strtolower(trim((string) $user));
        $ip = rcube_utils::remote_addr();
        $keys = ['ip' => $ip];
        if ($user !== '') {
            $keys['uip'] = $user . '|' . $ip;
            $keys['user'] = $user;
        }

        return $keys;
    }

    private static function rl_db()
    {
        static $ready = false;
        $db = rcube::get_instance()->get_dbh();
        if (!$ready) {
            synapse_schema::table($db, 'synapse_ratelimit');
            $ready = true;
        }

        return $db;
    }

    /**
     * The public demo build: the config flag, the demo plugin in the plugin list and on disk, and the sample-mail
     * storage, so no real mailbox can get the demo's fixed codes from one config line.
     */
    public static function demo_build()
    {
        $config = rcube::get_instance()->config;

        return $config->get('synapse_demo') === true && $config->get('storage_driver') === 'demo'
            && in_array('synapse_demo', (array) $config->get('plugins'), true) && is_file(INSTALL_PATH . 'plugins/synapse_demo/synapse_demo.php');
    }

    /**
     * The key ring (CORE-002..004): created on the first request after the update. Each database records the key
     * its stored secrets were last re-encrypted to (keys_kid); when that is not the current key (first run, a
     * restore, another database) they are re-encrypted once. Nothing to do in the usual case.
     */
    public static function ensure_keys()
    {
        static $done = false;
        if ($done) {
            return null;
        }
        $done = true;
        if (is_file(INSTALL_PATH . synapse_update::JOURNAL)) {
            return null; // as for migrations: nothing is re-encrypted while files are being replaced
        }
        synapse_keys::ensure();
        $kid = synapse_secret::ring()['current'];
        if ($kid === null || self::setting('keys_kid') === $kid) {
            return null;
        }
        // one request (or bin/schema.php, bin/tasks.php) re-encrypts; web requests that find it busy go on (every key
        // in the ring still opens its values) instead of waiting for it (review P4)
        $res = synapse_keys::locked(static function () use ($kid) {
            self::$settings = null;
            if (self::setting('keys_kid') === $kid) {
                return null;
            }
            @set_time_limit(300);
            $res = synapse_keys::rekey_all(rcube::get_instance()->get_dbh());
            self::set_setting('keys_kid', $kid); // unreadable values stay unreadable: not tried again on every request

            return $res;
        }, PHP_SAPI === 'cli');
        if ($res === null) {
            return null;
        }
        rcube::write_log('synapse_security', self::log_safe("SynapseMail stored secrets re-encrypted to key {$kid}: {$res['done']}, already current: {$res['kept']}, unreadable: {$res['failed']}"));

        return $res;
    }

    /**
     * An update that stopped half way (CORE-007) is undone on the next request: the previous files come back from
     * the rollback copy, and the admin panel says so. One file check per request when nothing happened.
     */
    public static function recover_update()
    {
        static $done = false;
        if ($done || !is_file(INSTALL_PATH . synapse_update::JOURNAL)) {
            return null;
        }
        $done = true;
        $res = synapse_update::recover(INSTALL_PATH, (int) self::setting('schema_version'), self::roundcube_schema());
        // a journal that cannot be undone, while every file of the running version is in place (for example the
        // admin extracted the release zip): nothing is mixed, so it is cleared and the database steps can run (A3)
        if ($res !== null && $res['error'] !== null && $res['to'] === self::VERSION
            && synapse_update::installed_intact(INSTALL_PATH, self::VERSION)['ok'] && synapse_update::clear_journal(INSTALL_PATH)) {
            $res['cleared'] = true;
            rcube::write_log('errors', self::log_safe("SynapseMail update to {$res['to']}: every file of {$res['to']} is in place, so the update journal was cleared ({$res['error']})"));
        }
        if ($res !== null) {
            self::set_setting('update_finish', '');
            self::set_setting('update_interrupted', json_encode($res + ['time' => time()]));
            rcube::write_log('errors', self::log_safe("SynapseMail update to {$res['to']} was interrupted; {$res['restored']} files put back"
                . ($res['error'] ? "; NOT fully undone: {$res['error']}" : '')));
            self::event('admin', "update to {$res['to']} was interrupted" . (!empty($res['cleared']) ? ', and its files were found complete'
                : ($res['error'] ? ' and could not be fully undone' : ' and undone')) . " ({$res['restored']} files put back)", 0);
        }

        return $res;
    }

    /**
     * Roundcube's own database update after a manual update (extracting the zip over the install): runs once when the
     * bundled Roundcube version changes, like the admin panel's update and the Docker start do. A failure is logged and
     * tried again after 5 minutes.
     */
    public static function ensure_roundcube_schema()
    {
        static $done = false;
        if ($done || !defined('RCMAIL_VERSION') || self::setting('roundcube_version') === RCMAIL_VERSION) {
            return null;
        }
        $done = true;
        if (is_file(INSTALL_PATH . synapse_update::JOURNAL)) {
            return null; // as for SynapseMail's migrations: not while files are being replaced (A4)
        }
        $err = json_decode((string) self::setting('roundcube_schema_error'), true);
        if (is_array($err) && (int) ($err['time'] ?? 0) > time() - 300) {
            return false;
        }
        // one request at a time (the lock SynapseMail's migrations use); a request that finds it busy goes on
        $dir = rcube::get_instance()->config->get('temp_dir') ?: INSTALL_PATH . 'temp';
        $lock = @fopen(rtrim($dir, '/') . '/synapse-schema.lock', 'c');
        if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return null;
        }
        try {
            self::$settings = null; // another request may have finished it while this one started
            if (self::setting('roundcube_version') === RCMAIL_VERSION) {
                return null;
            }
            try {
                $ok = (bool) \rcmail_utils::db_update(INSTALL_PATH . 'SQL', 'roundcube', null, ['quiet' => true]);
            } catch (\Throwable $e) {
                $ok = false;
            }
            if ($ok) {
                self::set_setting('roundcube_version', RCMAIL_VERSION);
                self::set_setting('roundcube_schema_error', '');
            } else {
                self::set_setting('roundcube_schema_error', json_encode(['time' => time(), 'version' => RCMAIL_VERSION]));
                rcube::write_log('errors', 'SynapseMail: the Roundcube database update for ' . RCMAIL_VERSION . ' did not finish');
            }
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        return $ok;
    }

    /** Roundcube's database schema version (system table), or null when it cannot be read */
    public static function roundcube_schema()
    {
        try {
            $v = \rcmail_utils::db_version('roundcube');
        } catch (\Throwable $e) {
            return null;
        }

        return $v !== null && $v !== '' ? (int) $v : null;
    }

    /** @var array|null synapse_settings rows of this request (loaded on first use) */
    private static $settings = null;

    /**
     * Runs pending schema migrations (CORE-001) once per request when the recorded version is behind. A failure is
     * logged and kept for the admin panel; webmail keeps running on the tables it already has.
     *
     * @param bool $force run even right after a failure (command line); never while an update journal exists
     * @return array|null the migration result, or null when nothing was pending
     */
    public static function ensure_schema($force = false)
    {
        static $last = null; // result of the run in this request (the plugin's init may have run it already)
        // an update is writing files, or one stopped and could not be undone: no migration under mixed files, not from
        // the command line either (review P5)
        if (is_file(INSTALL_PATH . synapse_update::JOURNAL)) {
            return null;
        }
        if ($last !== null && (!$force || $last['ok'])) {
            return $force ? $last : null;
        }
        if (!$force && (int) self::setting('schema_version') >= synapse_schema::LATEST) {
            // an error recorded for a migration this version does not have (an update that failed and was undone) is
            // stale: left in place, the next update's finish step would take it for a new failure and undo it (A11)
            if ((string) self::setting('schema_error') !== '') {
                self::set_setting('schema_error', '');
            }

            return null;
        }
        // after a failure, webmail and the panel try again every 5 minutes (not on every request); the CLI always tries
        $err = json_decode((string) self::setting('schema_error'), true);
        if (!$force && is_array($err) && (int) ($err['time'] ?? 0) > time() - 300) {
            return null;
        }
        $rc = rcube::get_instance();
        $res = synapse_schema::migrate($rc->get_dbh(), synapse_schema::sqlite_file($rc->config->get('db_dsnw')), $rc->config->get('temp_dir') ?: INSTALL_PATH . 'temp', $force ? 0 : 300);
        self::$settings = null; // the migration wrote schema_version and schema_error
        $last = $res;
        if (!$res['ok']) {
            rcube::write_log('errors', self::log_safe('SynapseMail database schema: ' . $res['error']));
        } elseif ($res['to'] > $res['from']) {
            rcube::write_log('synapse_security', self::log_safe("SynapseMail database schema: version {$res['from']} to {$res['to']}"
                . ($res['snapshot'] ? ", copy in db/{$res['snapshot']}" : '')));
        }

        return $res;
    }

    /** Server-wide settings changed in the admin panel (table synapse_settings); null = not set, use config */
    public static function setting($name)
    {
        if (self::$settings === null) {
            self::$settings = [];
            $db = self::settings_db();
            $res = $db->query('SELECT `k`, `v` FROM ' . $db->table_name('synapse_settings', true));
            while ($res && ($row = $db->fetch_assoc($res))) {
                self::$settings[$row['k']] = $row['v'];
            }
        }

        return self::$settings[$name] ?? null;
    }

    public static function set_setting($name, $value)
    {
        $db = self::settings_db();
        $table = $db->table_name('synapse_settings', true);
        $db->query("DELETE FROM {$table} WHERE `k` = ?", $name);
        $db->query("INSERT INTO {$table} (`k`, `v`) VALUES (?, ?)", $name, (string) $value);
        if (self::$settings !== null) {
            self::$settings[$name] = (string) $value;
        }
    }

    private static function settings_db()
    {
        static $ready = false;
        $db = rcube::get_instance()->get_dbh();
        if (!$ready) {
            synapse_schema::table($db, 'synapse_settings');
            $ready = true;
        }

        return $db;
    }

    private static function rl_key($scope, $value)
    {
        // hashed: the table never stores addresses or IPs in clear
        return hash('sha256', $scope . '|' . $value);
    }

    /** @return int seconds until the longest active block ends (0 = not blocked) */
    public static function rl_blocked(array $keys)
    {
        $db = self::rl_db();
        $now = time();
        $wait = 0;
        foreach ($keys as $scope => $value) {
            $res = $db->query('SELECT `blocked_until` FROM ' . $db->table_name('synapse_ratelimit', true) . ' WHERE `k` = ?', self::rl_key($scope, $value));
            if ($row = $db->fetch_assoc($res)) {
                $wait = max($wait, (int) $row['blocked_until'] - $now);
            }
        }

        return $wait;
    }

    /** Count a failure on each key (one atomic statement each); a key blocks when it reaches its limit */
    public static function rl_fail(array $keys)
    {
        $db = self::rl_db();
        $table = $db->table_name('synapse_ratelimit', true);
        $now = time();
        foreach ($keys as $scope => $value) {
            synapse_atomic::rl_fail($db, $table, self::rl_key($scope, $value), $now, self::RL_WINDOW, self::RL_LIMITS[$scope], self::RL_BLOCK_SECONDS);
        }

        // occasional cleanup of expired rows
        if (random_int(1, 50) === 1) {
            $db->query("DELETE FROM {$table} WHERE `blocked_until` < ? AND `since` < ?", $now, $now - self::RL_WINDOW);
        }
    }

    /**
     * Before checking a guess: take one attempt on every key. Returns 0 when taken, else the seconds to wait (the key
     * is blocked, or parallel requests hold every attempt the limit allows). Settle with rl_settle() afterwards.
     */
    public static function rl_take(array $keys)
    {
        $db = self::rl_db();
        $table = $db->table_name('synapse_ratelimit', true);
        $now = time();
        $taken = [];
        foreach ($keys as $scope => $value) {
            $k = self::rl_key($scope, $value);
            if (!synapse_atomic::rl_take($db, $table, $k, $now, self::RL_WINDOW, self::RL_LIMITS[$scope])) {
                // give back what this request already took
                foreach ($taken as $t) {
                    synapse_atomic::rl_settle($db, $table, $t, true, $now, 0, 0);
                }

                return max(1, synapse_atomic::rl_wait($db, $table, $k, $now));
            }
            $taken[] = $k;
        }

        return 0;
    }

    /** After rl_take(): a correct guess gives the attempts back, a wrong one keeps them (and blocks at the limit) */
    public static function rl_settle(array $keys, $ok)
    {
        $db = self::rl_db();
        $table = $db->table_name('synapse_ratelimit', true);
        foreach ($keys as $scope => $value) {
            synapse_atomic::rl_settle($db, $table, self::rl_key($scope, $value), (bool) $ok, time(), self::RL_LIMITS[$scope], self::RL_BLOCK_SECONDS);
        }
    }

    public static function rl_clear($scope, $value)
    {
        $db = self::rl_db();
        $db->query('DELETE FROM ' . $db->table_name('synapse_ratelimit', true) . ' WHERE `k` = ?', self::rl_key($scope, $value));
    }

    /** One line in logs/synapse_security.log (never passwords or codes) */
    /** A line in logs/synapse_security.log and a security event (CORE-012); $kind: see synapse_events::KINDS */
    public static function security_log($message, $kind = null)
    {
        rcube::write_log('synapse_security', self::log_safe($message . ' from ' . rcube_utils::remote_ip()));
        self::event($kind ?? synapse_events::kind_of($message), $message);
    }

    /**
     * A security event without a log line: stored in the bounded event table and passed to the plugin hook
     * synapse_security_event. Never stops the request it describes.
     */
    public static function event($kind, $detail, $user_id = null)
    {
        $rc = rcube::get_instance();
        $uid = $user_id ?? (isset($rc->user) && $rc->user && $rc->user->ID ? (int) $rc->user->ID : 0);
        $ip = (string) rcube_utils::remote_ip();
        try {
            $detail = self::log_safe((string) $detail);
            $kind = synapse_events::record($rc->get_dbh(), $kind, $detail, $uid, $ip);
        } catch (\Throwable $e) {
            return;
        }
        if (isset($rc->plugins)) {
            $rc->plugins->exec_hook('synapse_security_event', ['kind' => $kind, 'detail' => $detail, 'user_id' => $uid, 'ip' => $ip, 'time' => time()]);
        }
    }

    /**
     * Text for a log line: line breaks, other control characters, Unicode line separators and direction marks are
     * written escaped (\\x0a), so a user name, host or message can never start a new (forged) entry.
     */
    public static function log_safe($text)
    {
        return preg_replace_callback('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\x8E\x8F\xA8-\xAE]|\xE2\x81[\xA6-\xA9]/',
            static function ($m) { return '\\x' . bin2hex($m[0]); }, (string) $text);
    }

    /**
     * State-changing and outward-connecting actions: POST with this session's request token (header or _token).
     * The token is required explicitly, because core's check lets an empty POST through.
     */
    public function require_post()
    {
        $rcmail = rcmail::get_instance();
        $given = (string) (rcube_utils::request_header('X-Roundcube-Request') ?: ($_POST['_token'] ?? ''));
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $given === '' || !hash_equals((string) $rcmail->get_request_token(), $given)
            || !$rcmail->check_request(rcube_utils::INPUT_POST)
        ) {
            $this->json(['ok' => false, 'message' => $this->gettext('invalidrequest')], 403);
        }
    }

    public function json(array $data, $status = 200)
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data);
        exit;
    }
}
