# ☁️ Mailbox backup to Backblaze B2

Copyright (c) 2026 SynapseCyber.io · Developed by Milad Ahmadipour · GPL-3.0-or-later

SynapseMail can copy **every mailbox and its own app data** to your Backblaze B2 bucket every day. The copies are
**encrypted on your server** for a **recovery key that only you keep**: your server can write backups, but it cannot
read them. With the **recovery kit** and access to your **Backblaze account** you can restore, on the same server or on
a new one if the old one is gone.

Everything is in **Admin › Mailbox backup**. Most changes there need your authenticator code (confirming or checking
a recovery key, testing a mailbox and deleting a stored password do not), and every action is written to the admin
log.

## ✅ What you need

- A **Backblaze B2** account and a **private** bucket.
- The PHP **sodium** extension. SynapseMail shows how to add it when it is missing:
  - **cPanel:** WHM › EasyApache 4 › Customize › PHP Extensions, add `sodium` for the PHP version SynapseMail uses.
  - **CloudLinux:** cPanel › Select PHP Version › Extensions › `sodium`.
  - **Plesk and other servers:** install the PHP sodium package for your PHP version (for example `php8.2-sodium`).
  - **Docker:** the SynapseMail image has it.
- **Scheduled tasks** (cron) every 15 minutes, for example
  `php /home/you/synapsemail/plugins/synapse_core/bin/tasks.php`. Without them you can still back up with **Run now**.
- The daily **app data copy** (users, settings, contacts, Send As, 2FA and the keys of stored passwords) needs the
  **SQLite** database, which SynapseMail uses by default. With MySQL or PostgreSQL, mailboxes are backed up as usual;
  back up the database with its own tools.

## 1️⃣ Create the bucket and a limited key

In your Backblaze account:

1. **Buckets › Create a Bucket.** Choose **Private**. Leave **Object Lock off** (see Retention and cost below).
2. **Application Keys › Add a New Application Key:**
   - **Allow access to bucket:** only this bucket.
   - **Type of access:** Read and Write.
   - **File name prefix:** the folder SynapseMail will use, for example `synapsemail/`. Recommended: the key then
     cannot touch anything else in the bucket.
   - **Do not use the master application key.** The key needs listFiles, readFiles, writeFiles and deleteFiles; it
     does not need to create or change buckets. A Read and Write key made on Backblaze's web page also carries other
     rights, such as changing bucket settings; SynapseMail uses only these four.
3. Note the **keyID** and **applicationKey** (Backblaze shows the key once), the **bucket name** and the **Bucket ID**.

## 2️⃣ Connect

Open **Admin › Mailbox backup**, enter the bucket name, Bucket ID, path (the folder, for example `synapsemail`), key ID
and application key, your authenticator code, and press **Test and connect**.

The test signs in, checks that the key may use this bucket with the four rights above and inside the path, lists the
path, then writes, reads back and deletes a tiny test file. **Nothing is saved unless every step passes**, and the page
says which step failed. The application key is stored encrypted on the server and never shown again.

## 3️⃣ The recovery key and the kit

After connecting, press **Create recovery key**. The key is shown **once**, with a **recovery kit**: a small text file
with the key, its fingerprint (for example `7F3A-91C2-0B4D-E8A1`), the bucket name, Bucket ID, path, and the steps to
restore. The application key is left out of the kit on purpose: a kit that gets lost opens nothing on its own.

1. **Download the kit**, and print it if you like.
2. **Confirm** it: paste the key back, or pick the kit file (it is read in your browser, not uploaded). **Backups start
   only after this**, so you know your copy is right before you need it.
3. **Keep it** in a password manager, and a printed copy somewhere safe. Not on this server and not in the bucket.

> ⚠️ **Without the recovery key nobody can restore these backups, not even SynapseCyber.** With the recovery key
> **and** access to the bucket, someone can read all backed-up mail **and the daily app data copy**. That copy holds
> this server's stored secrets: the master logins of your mail servers, saved mailbox passwords and the Backblaze
> application key. **So the recovery key opens your mail server too**, not only the backed-up mail. Keep the key and
> the bucket access safe, and keep them apart.

- **Check a recovery key** at any time on the Backups tab. It is checked and not stored.
- **Replace the recovery key** if it may have leaked, or you lost the kit while the server still runs. New backups use
  the new key at once; keep the old kit until the backups made with it are deleted by retention.

## 4️⃣ Mailboxes and how they are read

Your server needs a way to read each mailbox while its user is signed out. On the **Mailboxes** tab, add the IMAP
server of your mailboxes (host, TLS on port 993 or STARTTLS on 143, the domains it serves). TLS is always used and the
certificate is checked. A server on your own network (10.x, 192.168.x, this machine) needs **Private or local
address** ticked.

Each mailbox gets the first route that fits:

| Route | When | What is stored |
|---|---|---|
| **R1** files on this server | SynapseMail runs in the same cPanel account as the mail (`~/mail/<domain>/<user>`) | nothing |
| **R2** master login | the mail server has a master login (you run it, for example on a VPS) | the master password, encrypted |
| **R3** mailbox password | the admin enters it, or the user turns on "Include my mailbox in backups" | that password, encrypted |
| **R4** while signed in | none of the above | nothing |

- **Master login (R2) on Dovecot:** add a master user, for example (Dovecot 2.3 syntax; for Dovecot 2.4, see the
  master users page of the [Dovecot documentation](https://doc.dovecot.org/)):

  ```
  auth_master_user_separator = *
  passdb {
    driver = passwd-file
    args = /etc/dovecot/master-users
    master = yes
    result_success = continue
  }
  ```

  with a line `backup:<hash>` in `/etc/dovecot/master-users` (make the hash with `doveadm pw -s SHA512-CRYPT`). In
  SynapseMail choose **Dovecot master user** and test it with one mailbox. **SASL PLAIN with an authorization id**
  works with servers that support it. A master login can read every mailbox on its server: keep its password safe.
- **A mailbox password (R3)** is tested with a sign-in before it is stored.
- **Users' own passwords:** when you allow it on the Mailboxes tab, users whose mailbox no other route reads see
  **Settings › Server Settings › Include my mailbox in backups**. Turning it off deletes their stored password, and so
  does turning your option off.
- **R4** backs up in short steps while the user is signed in: up to 8 seconds added to one webmail refresh every 2
  minutes, with the user's own session.
- Mailboxes appear in the list after their first sign-in, or when you add them. Untick a mailbox to stop backing it
  up. **Other inboxes** that users add in SynapseMail are not backed up.

## 5️⃣ Daily runs

- Each **backup day** starts at the **daily start time** (server time) and copies every included mailbox and the app
  data **in full**.
- The scheduled tasks spend at most **Time per cron run** on backups (1 to 14 minutes, default 4). A run that stops
  continues next time from the last uploaded file.
- **Run now** works while the page is open, in steps of 20 seconds, for hosts without scheduled tasks.
- The **Backup runs** card shows each mailbox's state, messages, size, and whether scheduled tasks run.
- A message moved into a folder that was already finished that day is in the next day's backup.

What the bucket holds:

```
<path>/SYNAPSEMAIL-BACKUP.json        which recovery key and which install; no secret
<path>/README-RESTORE.txt             a short note for whoever finds the bucket
<path>/2026-12-05/_app/               the app data copy
<path>/2026-12-05/<mailbox>/000001.smb ... manifest.smb
```

`<mailbox>` is the address, or a keyed hash of it when you choose **Folder names: Keyed hash** (then Backblaze and
anyone with bucket access do not see addresses). The content is always encrypted. The manifest is written last; a
backup without one is never used.

## ♻️ Retention and cost

- **Keep backups for (days):** once a day, after the day's backups, day folders older than this are deleted, every
  version of every file. A change takes effect at the next run.
- **The newest good backup of each mailbox always stays**, even when it is older, also for a mailbox you removed from
  the list. Delete such a folder by hand in your Backblaze account if you want it gone.
- Old backups are deleted only when this server's date agrees with Backblaze's within a day. A wrong server clock never
  makes your history look old; the page says what to fix.
- **Object Lock:** keep it off, or set its period no longer than your retention. Otherwise Backblaze refuses the
  deletions and the page says so.
- **Lifecycle rule (optional):** in the bucket's Lifecycle Settings, "Keep only the last version of the file" cleans up
  older versions that a resumed upload leaves. Do not use a rule that hides files sooner than your retention.
- **Cost:** each day is a **full copy**, so the bucket holds about **total mailbox size × days kept**. At the price of
  December 2026 ($6.95 per TB per month, downloads free up to three times what you store), 30 days of 10 GB of mail is
  300 GB, about $2 a month. The Backups tab shows an estimate for your mail; check Backblaze's pricing page for current
  prices.

## 🔁 Restore

On the **Restore** tab, pick a day and a backup, then:

- **Restore into:** a mailbox in the list. **Where:** a new folder **"Restored <day>"** (default, nothing is
  overwritten), or the **original folders** (messages that are still there may get a second copy). **Only this
  folder** restores one folder of the backup.
- **Test restore** downloads and checks every file and counts the messages. Nothing is written. A good drill now and
  then.
- Enter the **recovery key** (or pick the kit file) and your authenticator code. The key stays in the page's memory for
  the steps and is never stored. If the page closes, enter the key again: the restore goes on where it stopped.
- A mailbox without a master login or stored password needs its **password for this restore**. It is not stored.
- **Restoring into another person's mailbox shows them that mail.** Choose the target with care.
- Every file is checked against the backup's manifest before anything of it is written. A file that was changed or
  replaced in the bucket stops the restore with a plain message.
- **Large mailboxes or a slow link:** use the command line on the server, which has no time limit:

  ```
  php plugins/synapse_core/bin/b2-restore.php --list --day=2026-12-05
  php plugins/synapse_core/bin/b2-restore.php --day=2026-12-05 --backup=name@example.com --into=name@example.com --test
  php plugins/synapse_core/bin/b2-restore.php --day=2026-12-05 --backup=name@example.com --into=name@example.com
  ```

  Add `--original` for the original folders, or `--folder=Sent` for one folder. The key is asked for at the prompt.

**App data:** choosing **App data** restores users, settings, contacts, Send As, 2FA and the keys of stored passwords as
they were that day. Everyone, including you, signs in again, with the admin account from the backup. This server keeps
its own backup connection, recovery key, mail servers and mailbox list. The data from before is saved in `db/` first.
This needs the SQLite database.

## 🚚 Moving to a new server

You need only the **recovery kit** and your **Backblaze account**.

1. **Old server, if it still runs:** check that the newest backup is complete (Backups tab), or press **Run now**.
2. **New server:** install SynapseMail, open **Admin › Mailbox backup**, pick your kit file under "Moving to a new
   server?" (it fills the bucket, Bucket ID, path and key), and enter an application key: the saved one, or a new one
   from your Backblaze account. Press **Test and connect**. The backups are found and checked against your key.
3. **Restore the app data** from the newest day (Restore tab › App data). Sign in again with the admin account from the
   backup.
4. **If the mail moved too:** create the mailboxes on the new mail server, add the mail server on the Mailboxes tab,
   then restore each mailbox into "Restored <day>" or its original folders.
5. **Take over the backups** (Backups tab). The new server writes the daily backups from now on; the old server sees
   this at its next run and stops.

If the old server is gone, skip step 1.

> ⚠️ **A copy of an install is not a move.** Files and database copied to another server or folder are the same
> install to the backups, so both would write the same backups. Disconnect mailbox backup on the copy (or on the old
> one) before its scheduled tasks run. To move, use the steps above.

## 🔐 Security notes

- **What others see:** Backblaze, and anyone with access to the bucket, see encrypted files, folder names (addresses,
  or hashes), sizes and dates. They cannot read mail, and they cannot plant a backup that a restore would accept:
  manifests carry a tag that only an install with your recovery key can make.
- **What this server keeps** (encrypted with its own keys): the application key, master logins and mailbox passwords,
  and two keys made from the recovery key, used to tag manifests and to hash folder names. **The recovery key itself is
  never stored.**
- **Someone who takes over this server** can write new backups but cannot read the old ones.
- **Two servers never write one backup set:** only the install that took over writes; the other one stops.

## 🧰 Troubleshooting

| The page says | What to do |
|---|---|
| The key is missing these rights | Create a key with **Read and Write** access. |
| The key only allows file names that start with … | Make the path start with the key's file name prefix, or use another key. |
| Backblaze is busy right now | Nothing to do: it tries again on the next run. |
| Old backups cannot be deleted: Backblaze refused it | Turn Object Lock off, or keep its period no longer than your retention. |
| This server's clock says …, but Backblaze says … | Set this server's date, time and time zone right. |
| Another SynapseMail install took over these backups | Expected after a move. Take over again only if this server should write. |
| … could not be downloaded within one step | Use the command line restore above. |
| PHP sodium extension needed | Add `sodium` as shown under "What you need" at the top. |

More help: [Troubleshooting](TROUBLESHOOTING.md).
