<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\I18n\Lang;

bootApp(['APP_ENV' => 'dev', 'LANG_DATA_DIR' => tmpDir('lang')]);      // no database: every setting has its default

const PL_CHARS = '/[ąćęłńóśźżĄĆĘŁŃÓŚŹŻ]/u';

/** @return array<string,array<string,string>> plik => tablica */
function langFiles(string $code): array
{
    $out = [];
    foreach (Lang::builtInFiles($code) as $f) {
        $out[basename($f)] = require $f;
    }
    return $out;
}

function params(string $s): array
{
    preg_match_all('/:([a-z][a-z0-9_]*)/', $s, $m);
    $p = array_unique($m[1]);
    sort($p);
    return $p;
}

group('Pliki języków: pl i en');
$pl = langFiles('pl');
$en = langFiles('en');
ok($pl !== [], 'są pliki app/lang/pl/*.php');
eq(array_keys($en), array_keys($pl), 'en ma te same pliki co pl');
$seen = [];
foreach ($pl as $file => $arr) {
    ok(is_array($arr), "pl/$file zwraca tablicę");
    $enArr = $en[$file] ?? [];
    $missing = array_diff(array_keys($arr), array_keys($enArr));
    $extra   = array_diff(array_keys($enArr), array_keys($arr));
    ok($missing === [], "en/$file: brak kluczy: " . implode(', ', array_slice($missing, 0, 10)));
    ok($extra === [], "en/$file: nadmiarowe klucze: " . implode(', ', array_slice($extra, 0, 10)));
    foreach ($arr as $k => $v) {
        ok(is_string($k) && preg_match('/^[a-z0-9_.]+$/', $k) === 1, "klucz w formacie [a-z0-9_.]: $k");
        ok(!isset($seen[$k]), "klucz $k tylko w jednym pliku (" . ($seen[$k] ?? '') . " / $file)");
        $seen[$k] = $file;
        ok(is_string($v) && $v !== '', "pl $k: niepusty tekst");
        ok(Lang::sanitizeValue((string) $v) !== null, "pl $k: przechodzi filtr wartości");
        if (isset($enArr[$k])) {
            ok(Lang::sanitizeValue((string) $enArr[$k]) !== null, "en $k: przechodzi filtr wartości");
            eq(params((string) $enArr[$k]), params((string) $v), "en $k: te same parametry");
            ok(!preg_match(PL_CHARS, (string) $enArr[$k]), "en $k: bez polskich znaków");
        }
    }
}
$plAll = Lang::load('pl');
$enAll = Lang::load('en');
eq(count($enAll), count($plAll), 'pl i en: tyle samo tekstów');
eq(Lang::coverage('en')['percent'], 100, 'en: pokrycie 100%');

group('Klucze użyte w kodzie istnieją');
$phpFiles = array_merge(
    glob(ROOT . '/app/src/*/*.php') ?: [],
    glob(ROOT . '/app/cli/*.php') ?: [],
    glob(ROOT . '/app/templates/*/*.php') ?: [],
    glob(ROOT . '/app/templates/*/*/*.php') ?: [],
    [ROOT . '/portal.php'],
    glob(ROOT . '/panel/*.php') ?: []
);
/**
 * The keys in the first argument of t(), h(), html() and Lang::site(), also in both branches of a condition, and the
 * beginnings of composed ones ('msg.name.' . $x).
 *
 * @return array{0:string[],1:string[]}
 */
function usedKeys(string $php): array
{
    $toks = array_values(array_filter(token_get_all($php), static fn($t): bool => !is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)));
    $text = static fn(int $i): string => is_array($toks[$i] ?? '') ? $toks[$i][1] : ($toks[$i] ?? '');
    $keys = $starts = [];
    foreach ($toks as $i => $t) {
        if (!is_array($t) || $t[0] !== T_STRING || !in_array($t[1], ['t', 'h', 'html', 'site'], true) || $text($i + 1) !== '('
            || in_array($text($i - 1), ['->', '?->', 'function'], true) || ($text($i - 1) === '::' && !str_ends_with($text($i - 2), 'Lang'))) {
            continue;
        }
        for ($depth = 1, $j = $i + 2; $depth > 0 && isset($toks[$j]); $j++) {
            $x = $text($j);
            if ($x === ',' && $depth === 1) {
                break;
            }
            $depth += in_array($x, ['(', '['], true) ? 1 : (in_array($x, [')', ']'], true) ? -1 : 0);
            if (preg_match('/^\'([a-z0-9_]+(?:\.[a-z0-9_]+)*\.?)\'$/D', $x, $m) === 1 && str_contains($m[1], '.')) {
                if ($text($j + 1) === '.' || str_ends_with($m[1], '.')) {
                    $starts[] = $m[1];
                } else {
                    $keys[] = $m[1];
                }
            }
        }
    }
    return [$keys, $starts];
}
$used = 0;
foreach ($phpFiles as $f) {
    [$keys, $starts] = usedKeys((string) file_get_contents($f));
    $where = basename(dirname($f)) . '/' . basename($f);
    foreach ($keys as $k) {
        $used++;
        ok(isset($plAll[$k]), "klucz $k ($where) istnieje w pl");
    }
    foreach (array_unique($starts) as $start) {
        ok(preg_grep('/^' . preg_quote($start, '/') . '/', array_keys($plAll)) !== [], "composed key: some key begins with $start ($where)");
    }
}
ok($used > 100, "kod używa tłumaczeń ($used wywołań)");
foreach (\App\Security\Captcha::PROVIDERS as $pid => $key) {
    ok(isset($plAll[$key]), "etykieta dostawcy $pid ($key)");
}
foreach (\App\Admin\LogRetention::OPTIONS as $opt) {
    ok(isset($plAll['panel.retention.opt_' . $opt]), "przechowywanie logów: etykieta opcji $opt");
}
$scripts = ['portal' => repoFile('assets/portal.js'), 'panel' => implode("\n", array_map('repoFile', panelScripts()))];
foreach ($scripts as $area => $src) {
    preg_match_all('/(?<![A-Za-z0-9_.$])t\(((?:[^()\'",]|\'[^\']*\'|\([^()]*\))*)/', $src, $m);
    preg_match_all('/\'([a-z0-9_]+(?:\.[a-z0-9_]+)+)\'/', implode("\n", $m[1]), $m);
    ok(count($m[1]) > 5, "skrypt ($area) używa t()");
    foreach ($m[1] as $k) {
        ok(isset($plAll["js.$area.$k"]), "skrypt ($area): klucz js.$area.$k istnieje w pl");
    }
    preg_match_all('/(?<![A-Za-z0-9_.$])plural\([^\'{}]*,\s*\'([a-z0-9_.]+)\'/', $src, $m);
    foreach (array_unique($m[1]) as $k) {
        ok(isset($plAll["js.$area.$k.one"], $plAll["js.$area.$k.few"], $plAll["js.$area.$k.many"]), "skrypt ($area): plural() js.$area.$k has .one, .few and .many");
    }
}

group('każdy tekst jest gdzieś używany');
$php = implode("\n", array_map('file_get_contents', array_merge($phpFiles, [ROOT . '/install.php'], glob(ROOT . '/plugins/custom_auth/*.php') ?: [], glob(ROOT . '/scripts/*.php') ?: [])));
$js  = ['portal' => (string) file_get_contents(ROOT . '/assets/portal.js'), 'panel' => implode("\n", array_map('file_get_contents', glob(ROOT . '/assets/panel/*.js') ?: []))];
$heads = static function (string $code, string $join): array {
    preg_match_all('/[\'"]([a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*[._])[\'"]\s*' . $join . '/', $code, $m);
    preg_match_all('/(?:=>|\?|:)\s*\'([a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*[._])\'|,\s*\'([a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+[._])\'\]/', $code, $n);
    return array_values(array_filter(array_unique(array_merge($m[1], $n[1], $n[2]))));
};
$unused = [];
foreach (array_keys($plAll) as $key) {
    [$code, $name, $join] = preg_match('/^js\.(portal|panel)\.(.+)$/', $key, $m) === 1 ? [$js[$m[1]], $m[2], '\+'] : [$php, $key, '\.'];
    $name = $join === '\+' ? (string) preg_replace('/\.(?:one|few|many)$/', '', $name) : $name;
    if (preg_match('/[\'"]' . preg_quote($name, '/') . '[\'"]/', $code) === 1) {
        continue;
    }
    foreach ($heads($code, $join) as $head) {
        if ($head !== 'js.' && str_starts_with($name, $head)) {
            continue 2;
        }
    }
    $unused[] = $key;
}
eq($unused, [], 'no text is left that nothing shows');

group('Bez polskich tekstów na sztywno');
/** Tekst szablonu poza blokami PHP i komentarzami HTML. */
function templateText(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $tok) {
        if (is_array($tok) && $tok[0] === T_INLINE_HTML) {
            $out .= $tok[1];
        }
    }
    return (string) preg_replace('/<!--.*?-->/s', '', $out);
}
/** Literały napisowe JS (komentarze pominięte). */
function jsLiterals(string $src): array
{
    $lits = [];
    preg_match_all('~(\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|`(?:[^`\\\\]|\\\\.)*`)|(//[^\n]*|/\*.*?\*/)~s', $src, $m, PREG_SET_ORDER);
    foreach ($m as $x) {
        if (($x[1] ?? '') !== '') {
            $lits[] = $x[1];
        }
    }
    return $lits;
}
foreach (array_merge(glob(ROOT . '/app/templates/*/*.php') ?: [], glob(ROOT . '/app/templates/*/*/*.php') ?: []) as $f) {
    $txt = templateText((string) file_get_contents($f));
    preg_match_all('/[^\s<>]*[ąćęłńóśźżĄĆĘŁŃÓŚŹŻ][^\s<>]*/u', $txt, $m);
    ok($m[0] === [], 'szablon ' . basename(dirname($f)) . '/' . basename($f) . ' bez polskiego tekstu: ' . implode(' ', array_slice($m[0], 0, 6)));
}
foreach ($scripts as $area => $src) {
    $bad = array_values(array_filter(jsLiterals($src), static fn($l) => preg_match(PL_CHARS, $l)));
    ok($bad === [], "skrypt ($area): literały bez polskich znaków: " . implode(' | ', array_slice($bad, 0, 5)));
}
foreach (array_merge(glob(ROOT . '/app/src/*/*.php') ?: [], glob(ROOT . '/app/cli/*.php') ?: [], [ROOT . '/portal.php'], glob(ROOT . '/panel/*.php') ?: [], glob(ROOT . '/plugins/custom_auth/*.php') ?: []) as $f) {
    $bad = array_column(array_filter(token_get_all((string) file_get_contents($f)),
        static fn($t): bool => is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && preg_match(PL_CHARS, $t[1]) === 1), 1);
    ok($bad === [], basename(dirname($f)) . '/' . basename($f) . ': bez polskich literałów, także w dzienniku: ' . implode(' | ', array_slice($bad, 0, 4)));
}

group('Wybór języka');
$_GET = []; $_COOKIE = []; $_SERVER['HTTP_ACCEPT_LANGUAGE'] = '';
eq(Lang::fromAcceptLanguage(['pl', 'en']), null, 'pusty Accept-Language -> brak');
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de-DE,de;q=0.9,en-US;q=0.8,en;q=0.7';
eq(Lang::fromAcceptLanguage(['pl', 'en']), 'en', 'Accept-Language: pierwszy WŁĄCZONY (de pominięty)');
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'en;q=0.3, pl;q=0.9';
eq(Lang::fromAcceptLanguage(['pl', 'en']), 'pl', 'Accept-Language: wyższa waga wygrywa');
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'fr';
eq(Lang::fromAcceptLanguage(['pl', 'en']), null, 'Accept-Language bez włączonego języka -> brak');

$resolve = static function (array $get, array $cookie, string $al): string {
    $_GET = $get; $_COOKIE = $cookie; $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $al;
    Lang::force(null);
    Lang::init();
    return Lang::current();
};
eq($resolve([], [], ''), 'en', 'nic (bez ustawienia default_language) -> angielski');
eq($resolve([], [], 'en-GB,en;q=0.9'), 'en', 'Accept-Language en -> en');
eq($resolve([], ['lang' => 'pl'], 'en'), 'pl', 'ciasteczko ma pierwszeństwo przed Accept-Language');
eq($resolve(['lang' => 'en'], ['lang' => 'pl'], 'pl'), 'en', '?lang= ma pierwszeństwo przed ciasteczkiem');
eq($resolve(['lang' => 'xx'], ['lang' => 'en'], ''), 'en', 'nieznany ?lang= pominięty');
eq($resolve([], ['lang' => '../../etc'], 'pl'), 'pl', 'śmieci w ciasteczku pominięte (dalej Accept-Language)');
eq($resolve(['lang' => ['pl']], [], ''), 'en', '?lang[]= (tablica) pominięte');
eq(Lang::FALLBACK_DEFAULT, 'en', 'bez ustawienia język domyślny = en; wzorzec kluczy = pl');
eq(Lang::REFERENCE, 'pl', 'wzorzec kluczy nadal pl');
Lang::force('en');
eq(Lang::t('common.footer.author'), $enAll['common.footer.author'], 't() w bieżącym języku');
eq(Lang::t('no.such.key'), 'no.such.key', 'brak klucza -> sam klucz');
Lang::force('pl');

group('instalator CLI (install.php) — angielski domyślnie, katalog en/pl');
$run = static function (string ...$args): array {
    [$rc, , $out, $err] = runPhp([ROOT . '/install.php', ...$args]);
    return [$rc, $out, $err];
};
[$rc, $o] = $run('--dump-catalogue');
$cat = json_decode($o, true);
ok($rc === 0 && is_array($cat) && isset($cat['en'], $cat['pl']), 'install.php --dump-catalogue: katalog en + pl');
$cat = is_array($cat) ? $cat : ['en' => [], 'pl' => []];
eq(array_keys($cat['pl']), array_keys($cat['en']), 'instalator: pl i en mają te same klucze (w tej samej kolejności)');
foreach ($cat['en'] as $k => $v) {
    eq(params((string) $v), params((string) ($cat['pl'][$k] ?? '')), "instalator $k: te same parametry");
    ok(!preg_match(PL_CHARS, (string) $v), "instalator en $k: bez polskich znaków");
}
$isrc = (string) file_get_contents(ROOT . '/install.php');
preg_match_all('/\bL\(\s*\'([a-z0-9_]+)\'\s*[,)]/', $isrc, $m);
ok(count($m[1]) > 30, 'instalator używa L()');
foreach (array_unique($m[1]) as $k) {
    ok(isset($cat['en'][$k]), "instalator: klucz $k istnieje");
}
$outside = (string) preg_replace(['~// catalogue:begin.*?// catalogue:end~s', '~^.*// bilingual question.*$~m'], '', $isrc);
ok(!preg_match(PL_CHARS, $outside), 'instalator: polski tekst tylko w katalogu');
[$rc, $o] = $run('--help');
ok($rc === 0 && str_contains($o, 'Usage: php install.php') && !preg_match(PL_CHARS, $o), '--help: po angielsku');
[$rc, , $e] = $run('--lang=xx');
ok($rc === 2 && str_contains($e, 'Unknown language'), '--lang=xx: odmowa (kod 2)');
ok(str_contains($isrc, "\$LANG = 'en';") && str_contains($isrc, "'en';\n    \$ui = "), 'instalator: domyślnie angielski (instalator i język interfejsu)');

group('Filtr wartości (wgrywane pakiety)');
foreach ([
    'Zwykły tekst', 'Tekst z <b>pogrubieniem</b> i <code>kodem</code>', 'Odnośnik <a href="https://example.org/x">tu</a>',
    'Względny <a href="/panel/">panel</a>', 'Linia<br>druga', '<span>x</span> <small>y</small>', '50% & więcej',
] as $good) {
    ok(Lang::sanitizeValue($good) !== null, 'przepuszcza: ' . $good);
}
foreach ([
    '<script>alert(1)</script>', '<img src=x onerror=alert(1)>', '<b onclick="x()">b</b>', '<a href="javascript:alert(1)">x</a>',
    '<a href="JaVaScRiPt:alert(1)">x</a>', '<a href="java&#115;cript:alert(1)">x</a>', '<a href="data:text/html,x">x</a>',
    '<a href="//evil.example/">x</a>', '<a href="https://ok" onmouseover="x">x</a>', '<?php system("id"); ?>', '<?= 1 ?>',
    '<iframe src="https://x"></iframe>', '<svg onload=alert(1)>', '<style>*{}</style>', '<div>x</div>', "a\x00b", "a\x1bb",
    str_repeat('a', 10001), "\xff\xfe", '<b style="x">y</b>', '<a title="x">y</a>', 'vbscript:msgbox(1)',
] as $bad) {
    ok(Lang::sanitizeValue($bad) === null, 'odrzuca: ' . substr(addcslashes($bad, "\0..\37"), 0, 60));
}

finish();
