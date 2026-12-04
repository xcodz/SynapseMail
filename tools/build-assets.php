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

/*
 * Build-time frontend weight (CE-009). Runs on the staged package (tools/build_release.sh), never on the repository:
 *
 *   php tools/build-assets.php <package app dir>      writes the two files below into the package
 *   php tools/build-assets.php --report <app dir>     prints what it would write, writes nothing
 *   php tools/build-assets.php --out <dir> <app dir>  writes the two files into <dir> (tools/ci-check.sh checks them)
 *
 * 1. skins/synapse/vendor/lucide.min.js becomes a subset: only the Lucide icons whose names appear in SynapseMail's
 *    own templates, scripts and plugin code, with a small createIcons() that does what Lucide's does (same default
 *    attributes, classes and attribute order). A name not in the subset warns once in the console and stays an
 *    empty element. The Lucide licence header stays on top.
 * 2. skins/synapse/ui.min.js is written next to ui.js: comments and indentation removed, every token and every line
 *    break kept, so the code means the same (no renaming, no reordering). Roundcube serves X.min.js in place of X.js
 *    when it exists (rcmail_output_html::file_mod, not in devel mode); ui.js stays in the package as the source.
 *
 * Plain PHP: the build needs no Node. The build stops on anything it does not understand.
 */

final class synapse_build_assets
{
    /**
     * Files whose quoted words may name icons (relative to the app dir). vendor/ folders, tests and localization are
     * skipped; the compose editor's bundle is scanned (its toolbar names its icons inside it).
     */
    public const SCAN = ['skins/synapse', 'plugins/synapse_core', 'plugins/synapse_editor', 'plugins/synapse_preview'];
    public const SCAN_EXT = ['html', 'js', 'php', 'inc'];

    /** icons the subset must always hold (a guard for the scan: each is built from parts or chosen at run time) */
    public const ALWAYS = ['x', 'check', 'folder', 'mail', 'search'];

    public static function fail($msg)
    {
        throw new RuntimeException($msg);
    }

    /* ---------- Lucide ---------- */

    /** Lucide's own name rule: "trash-2" -> "Trash2", "arrow-down-wide-narrow" -> "ArrowDownWideNarrow" */
    public static function pascal($name)
    {
        return preg_replace_callback('/(\w)(\w*)(_|-|\s*)/', static function ($m) {
            return strtoupper($m[1]) . strtolower($m[2]);
        }, $name);
    }

    /** End offset (exclusive) of the bracketed JS value starting at $i ('[' or '{'), skipping double-quoted strings */
    private static function bracket_end($s, $i)
    {
        $depth = 0;
        $n = strlen($s);
        for (; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '"') {
                for ($i++; $i < $n && $s[$i] !== '"'; $i++) {
                    if ($s[$i] === '\\') {
                        $i++;
                    }
                }
            } elseif ($c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ']' || $c === '}') {
                if (--$depth === 0) {
                    return $i + 1;
                }
            }
        }
        self::fail('lucide: unbalanced brackets');
    }

    /** A Lucide JS literal (unquoted keys, double-quoted strings, numbers) as PHP data */
    private static function literal($js)
    {
        $json = preg_replace('/([{,])([A-Za-z_$][\w$]*):/', '$1"$2":', $js);
        $v = json_decode($json, true);
        if ($v === null) {
            self::fail('lucide: cannot read an icon definition');
        }

        return $v;
    }

    /** The bundle read: [licence header, default attributes, [PascalName => var], source] */
    public static function lucide_parse($src)
    {
        if (!preg_match('#^\s*(/\*\*.*?@license lucide v([0-9.]+).*?\*/)#s', $src, $hm)) {
            self::fail('lucide: licence header not found');
        }
        if (!preg_match('/([\w$]+)=Object\.freeze\(\{__proto__:null,/', $src, $m, PREG_OFFSET_CAPTURE)) {
            self::fail('lucide: icon table not found');
        }
        $start = $m[0][1] + strlen($m[0][0]) - strlen('{__proto__:null,');
        $table = substr($src, $start, self::bracket_end($src, $start) - $start);
        preg_match_all('/([A-Z][A-Za-z0-9]*):([\w$]+)/', $table, $pairs, PREG_SET_ORDER);
        $map = [];
        foreach ($pairs as $p) {
            $map[$p[1]] = $p[2];
        }
        if (count($map) < 1000 || !preg_match('/[,;]h=(\{xmlns:[^}]*\})/', $src, $dm)) {
            self::fail('lucide: icon table or default attributes not recognised');
        }

        return [$hm[1], $hm[2], self::literal($dm[1]), $map, $src];
    }

    /** The child nodes of one icon: [[tag, attrs], ...] */
    public static function lucide_icon($src, $var)
    {
        if (!preg_match('/(?<=[,;\s])' . preg_quote($var, '/') . '=\["svg",h,(?=\[)/', $src, $m, PREG_OFFSET_CAPTURE)) {
            self::fail("lucide: definition of $var not found");
        }
        $i = $m[0][1] + strlen($m[0][0]);

        return self::literal(substr($src, $i, self::bracket_end($src, $i) - $i));
    }

    /** Every Lucide name (PascalCase) a word in SynapseMail's own files resolves to */
    public static function used_names($app, array $map)
    {
        $used = [];
        foreach (self::ALWAYS as $w) {
            $used[self::pascal($w)] = true;
        }
        foreach (self::SCAN as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$app/$dir", FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $rel = substr($f->getPathname(), strlen($app) + 1);
                if (!in_array(strtolower($f->getExtension()), self::SCAN_EXT, true) || preg_match('#(^|/)(vendor|tests|localization)/|\.min\.js$#', $rel)) {
                    continue;
                }
                // a quoted word or an attribute value: "mail", 'trash-2', data-icon="square-pen"
                preg_match_all('/["\'`]([a-z][a-z0-9]*(?:-[a-z0-9]+)*)["\'`]/', (string) file_get_contents($f->getPathname()), $m);
                foreach (array_unique($m[1]) as $w) {
                    if (isset($map[$p = self::pascal($w)])) {
                        $used[$p] = true;
                    }
                }
            }
        }
        foreach (array_keys($used) as $p) {
            if (!isset($map[$p])) {
                self::fail("lucide: required icon $p is not in the bundle");
            }
        }
        ksort($used);

        return array_keys($used);
    }

    /** The subset bundle (same global API: lucide.createIcons, lucide.icons, lucide.createElement) */
    public static function lucide_subset($src, $app)
    {
        [$header, $version, $defaults, $map, $src] = self::lucide_parse($src);
        $icons = [];
        foreach (self::used_names($app, $map) as $p) {
            $icons[$p] = self::lucide_icon($src, $map[$p]);
        }
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $js = $header . "\n"
            . "/* SynapseMail build (tools/build-assets.php): " . count($icons) . ' of ' . count($map) . " Lucide $version icons, the ones this release names */\n"
            . '(function(g){"use strict";'
            . 'var D=' . json_encode($defaults, $flags) . ',I=' . json_encode($icons, $flags) . ';'
            . 'function el(t,a,c){var e=document.createElementNS("http://www.w3.org/2000/svg",t);Object.keys(a).forEach(function(k){e.setAttribute(k,String(a[k]))});'
            . '(c||[]).forEach(function(x){e.appendChild(el(x[0],x[1],x[2]))});return e}'
            . 'function pascal(n){return n.replace(/(\w)(\w*)(_|-|\s*)/g,function(m,a,b){return a.toUpperCase()+b.toLowerCase()})}'
            . 'function cls(v){return typeof v=="string"?v:!v||!v.class?"":typeof v.class=="string"?v.class.split(" "):Array.isArray(v.class)?v.class:""}'
            . 'var W={};'
            . 'function createIcons(o){o=o||{};var name=o.nameAttr||"data-lucide",icons=o.icons||I,attrs=o.attrs||{};'
            . 'document.querySelectorAll("["+name+"]").forEach(function(t){var n=t.getAttribute(name);if(n==null)return;var d=icons[pascal(n)];'
            . 'if(!d){if(!W[n]){W[n]=1;console.warn("SynapseMail: icon \\""+n+"\\" is not in this build\'s Lucide subset ("+t.outerHTML+")")}return}'
            . 'var own={};Array.prototype.forEach.call(t.attributes,function(x){own[x.name]=x.value});'
            . 'var a=Object.assign({},D,{"data-lucide":n},attrs,own),c=["lucide","lucide-"+n,own,attrs].map(cls).reduce(function(r,x){return r.concat(x)},[])'
            . '.map(function(x){return x.trim()}).filter(Boolean).filter(function(x,i,l){return l.indexOf(x)===i}).join(" ");'
            . 'if(c)a.class=c;if(t.parentNode)t.parentNode.replaceChild(el("svg",a,d),t)})}'
            . 'g.lucide={createIcons:createIcons,icons:I,createElement:function(i){return el(i[0],i[1],i[2])}}'
            . "})(this);\n";

        return [$js, count($icons), count($map)];
    }

    /* ---------- JS: comments and indentation out, tokens and line breaks kept ---------- */

    private const REGEX_AFTER_WORD = ['return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await'];

    /** The tokens of a script: [[type, text, newline before], ...]; type is word, num, str, tpl, re or punct */
    public static function js_tokens($s)
    {
        $out = [];
        $n = strlen($s);
        $i = 0;
        $nl = false;
        $prev = null;
        while ($i < $n) {
            $c = $s[$i];
            if ($c === "\n") {
                $nl = true;
                $i++;
                continue;
            }
            if (ctype_space($c)) {
                $i++;
                continue;
            }
            $two = substr($s, $i, 2);
            if ($two === '//') {
                $e = strpos($s, "\n", $i);
                $i = $e === false ? $n : $e;
                continue;
            }
            if ($two === '/*') {
                $e = strpos($s, '*/', $i + 2);
                if ($e === false) {
                    self::fail('js: open comment');
                }
                // a licence comment (/*! ...) is kept
                if (($s[$i + 2] ?? '') === '!') {
                    $out[] = ['cmt', substr($s, $i, $e + 2 - $i), $nl];
                    $nl = false;
                }
                if (strpos(substr($s, $i, $e - $i), "\n") !== false) {
                    $nl = true;
                }
                $i = $e + 2;
                continue;
            }
            $start = $i;
            if ($c === '"' || $c === "'") {
                for ($i++; $i < $n && $s[$i] !== $c; $i++) {
                    if ($s[$i] === '\\') {
                        $i++;
                    } elseif ($s[$i] === "\n") {
                        self::fail('js: line break in a string');
                    }
                }
                $type = 'str';
                $i++;
            } elseif ($c === '`') {
                $depth = 0;
                for ($i++; $i < $n; $i++) {
                    if ($s[$i] === '\\') {
                        $i++;
                    } elseif ($depth === 0 && $s[$i] === '`') {
                        break;
                    } elseif ($s[$i] === '$' && ($s[$i + 1] ?? '') === '{') {
                        $depth++;
                        $i++;
                    } elseif ($depth > 0 && $s[$i] === '}') {
                        $depth--;
                    } elseif ($depth > 0 && ($s[$i] === '`' || $s[$i] === '/')) {
                        self::fail('js: template literal too complex for this tool');
                    }
                }
                $type = 'tpl';
                $i++;
            } elseif ($c === '/' && self::regex_may_start($prev)) {
                $class = false;
                for ($i++; $i < $n; $i++) {
                    $ch = $s[$i];
                    if ($ch === '\\') {
                        $i++;
                    } elseif ($ch === '[') {
                        $class = true;
                    } elseif ($ch === ']') {
                        $class = false;
                    } elseif ($ch === '/' && !$class) {
                        break;
                    } elseif ($ch === "\n") {
                        self::fail('js: line break in a regular expression at byte ' . $start);
                    }
                }
                for ($i++; $i < $n && ctype_alpha($s[$i]); $i++);
                $type = 're';
            } elseif (preg_match('/\G[A-Za-z_$\x80-\xff][\w$\x80-\xff]*/', $s, $m, 0, $i)) {
                $i += strlen($m[0]);
                $type = 'word';
            } elseif (preg_match('/\G(?:0[xX][0-9a-fA-F]+|(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?)/', $s, $m, 0, $i)) {
                $i += strlen($m[0]);
                $type = 'num';
            } elseif (preg_match('/\G(?:>>>=|\.\.\.|===|!==|\*\*=|<<=|>>=|>>>|\?\?=|&&=|\|\|=|=>|==|!=|<=|>=|&&|\|\||\?\?|\?\.|\+\+|--|\+=|-=|\*=|\/=|%=|&=|\|=|\^=|\*\*|<<|>>|[{}()\[\];,<>+\-*\/%&|^!~?:=.@#])/', $s, $m, 0, $i)) {
                $i += strlen($m[0]);
                $type = 'punct';
            } else {
                self::fail('js: unexpected character at byte ' . $i);
            }
            $prev = [$type, substr($s, $start, $i - $start)];
            $out[] = [$type, $prev[1], $nl];
            $nl = false;
        }

        return $out;
    }

    private static function regex_may_start($prev)
    {
        if ($prev === null) {
            return true;
        }
        [$type, $text] = $prev;
        if ($type === 'word') {
            return in_array($text, self::REGEX_AFTER_WORD, true);
        }
        if ($type === 'punct') {
            return !in_array($text, [')', ']', '}', '++', '--'], true);
        }

        return false;
    }

    /** The script without comments and indentation (licence comments kept) */
    public static function js_min($s)
    {
        $out = '';
        $last = null;
        foreach (self::js_tokens($s) as [$type, $text, $nl]) {
            if ($last !== null) {
                if ($nl) {
                    $out .= "\n";
                } elseif (self::needs_space($last, $text)) {
                    $out .= ' ';
                }
            }
            $out .= $text;
            $last = $text;
        }

        return $out . "\n";
    }

    private static function needs_space($a, $b)
    {
        $wa = preg_match('/[\w$\x80-\xff]$/', $a);
        $wb = preg_match('/^[\w$\x80-\xff]/', $b);
        if ($wa && $wb) {
            return true;
        }
        $ea = substr($a, -1);
        $sb = $b[0];

        // "a + +b", "a - -b", "a / /re/" and a number before ".": keep them apart
        return ($ea === '+' && $sb === '+') || ($ea === '-' && $sb === '-') || ($ea === '/' && $sb === '/') || (preg_match('/^\d+$/', $a) && $sb === '.');
    }

    /** Token texts of a script, for comparing a source with its minified form */
    public static function js_texts($s)
    {
        return array_column(array_filter(self::js_tokens($s), static function ($t) { return $t[0] !== 'cmt'; }), 1);
    }

    /* ---------- the build step ---------- */

    /** Builds both files; writes them into the app ($out null), into $out (a folder), or nowhere ($write false) */
    public static function run($app, $write, $out = null)
    {
        $app = rtrim($app, '/');
        $lucide = "$app/skins/synapse/vendor/lucide.min.js";
        $ui = "$app/skins/synapse/ui.js";
        foreach ([$lucide, $ui] as $f) {
            if (!is_file($f)) {
                self::fail('missing ' . $f);
            }
        }
        [$subset, $kept, $all] = self::lucide_subset((string) file_get_contents($lucide), $app);
        $src = (string) file_get_contents($ui);
        $min = self::js_min($src);
        // the minified script must hold exactly the source's tokens
        if (self::js_texts($min) !== self::js_texts($src)) {
            self::fail('ui.min.js: tokens differ from ui.js');
        }
        $report = sprintf("lucide.min.js: %d of %d icons, %d -> %d bytes\nui.min.js: %d -> %d bytes\n",
            $kept, $all, filesize($lucide), strlen($subset), strlen($src), strlen($min));
        // nothing is written before both files are built and checked
        if ($write && $out !== null) {
            file_put_contents(rtrim($out, '/') . '/lucide.min.js', $subset);
            file_put_contents(rtrim($out, '/') . '/ui.min.js', $min);
        } elseif ($write) {
            file_put_contents($lucide, $subset);
            file_put_contents("$app/skins/synapse/ui.min.js", $min);
        }

        return $report;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $args = array_slice($argv, 1);
    $report = $args && $args[0] === '--report';
    $out = $args && $args[0] === '--out' ? ($args[1] ?? '') : null;
    $dir = $report ? ($args[1] ?? '') : ($out !== null ? ($args[2] ?? '') : ($args[0] ?? ''));
    if ($dir === '' || !is_dir($dir) || ($out !== null && !is_dir($out))) {
        fwrite(STDERR, "usage: php tools/build-assets.php [--report | --out <dir>] <app dir>\n");
        exit(2);
    }
    try {
        echo synapse_build_assets::run($dir, !$report, $out);
    } catch (RuntimeException $e) {
        fwrite(STDERR, 'build-assets: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
