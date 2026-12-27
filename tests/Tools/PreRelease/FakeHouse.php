<?php

/**
 * This file is part of milpa/devtools — the generate-verify-inspect developer loop of the Milpa
 * PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Tools\PreRelease;

use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\House;

/**
 * A house small enough to break one thing at a time: a `coa`, a web entry and a `composer` that run as real processes.
 *
 * It answers the way milpa/framework 0.65.0 and milpa/app-runtime 0.253.0 were measured to answer. A fault
 * is one line in `.fault`, read by whichever script it concerns, so a control changes one answer and no other.
 */
final class FakeHouse
{
    private const COA = <<<'PHP'
        <?php
        $root = dirname(__DIR__);
        $fault = is_file("$root/.fault") ? trim(file_get_contents("$root/.fault")) : '';
        $args = array_slice($argv, 1);
        $op = array_shift($args) ?? '';
        $has = static fn (string $flag): bool => in_array($flag, $args, true);
        $say = static function (array $answer, int $exit = 0): never { echo json_encode($answer, JSON_UNESCAPED_SLASHES), "\n"; exit($exit); };
        $no = static fn (string $why) => $say(['ok' => false, 'error' => $why], 1);
        $enabled = array_keys(json_decode(file_get_contents("$root/composer.json"), true)['require']);

        if ($fault === "coa hangs on $op") { sleep(30); }
        if ($op === 'list') {
            if ($fault === 'the list is not JSON') { echo "Notice: something\n"; }
            $names = ['list', 'capabilities'];
            foreach (['rcread', 'rcwrite'] as $probe) { if (is_file("$root/src/ReleaseProbe.php")) { $names[] = $probe; } }
            foreach ($enabled as $package) { $names[] = "op-of-$package"; }
            if ($fault === 'a command stays' && is_file("$root/.came-back")) { $names[] = 'leftover'; }
            $say(['ok' => true, 'read' => array_map(static fn ($name) => ['command' => $name], $names), 'change' => []]);
        }
        if ($op === 'mcp') {
            if (!in_array('milpa/mcp-server', $enabled, true)) {
                if ($fault === 'mcp answers while it is off') { echo "{}\n"; exit(0); }
                fwrite(STDERR, "MCP surface not enabled.\n"); exit(1);
            }
            if ($fault === 'mcp prints a notice') { echo "Deprecated: x\n"; }
            while (($line = fgets(STDIN)) !== false) {
                $call = json_decode($line, true); $name = $call['params']['name'] ?? '';
                if (!isset($call['id'])) { continue; }
                if ($name === 'rcwrite' && $fault === 'mcp writes unsigned') { touch("$root/rc-written"); }
                $text = $name === 'rcread' ? ['success' => true, 'data' => ['seen' => $fault === 'mcp reads something else' ? 'B' : 'A']] : ['success' => $fault === 'mcp says it wrote'];
                $tools = $fault === 'mcp hides a tool' ? ['rcread'] : ['rcread', 'rcwrite'];
                $result = match ($call['method']) {
                    'initialize' => $fault === 'mcp has no handshake' ? [] : ['protocolVersion' => '2025-06-18'],
                    'tools/list' => ['tools' => array_map(static fn ($tool) => ['name' => $tool], $tools)],
                    default => ['content' => [['type' => 'text', 'text' => json_encode($text)]]],
                };
                if ($fault === 'mcp answers half') { exit(0); }
                echo json_encode(['jsonrpc' => '2.0', 'id' => $call['id'], 'result' => $result]), "\n";
            }
            exit(0);
        }
        if ($op === 'doctor') {
            $can = $fault !== 'an older doctor' && $fault !== 'an older doctor finds a fault';
            if ($has('--help')) {
                if ($fault === 'the doctor has no help') { exit(255); }
                echo "Usage: php bin/coa doctor\n", $can ? "  --ci    Fail when the service is unavailable\n  --json  One document\n" : "  Diagnose the house, and say what --citation means\n"; exit(0);
            }
            if (!$can) { if ($args !== []) { $no('«doctor» has no flag ' . $args[0]); } echo "healthy\n"; exit($fault === 'an older doctor finds a fault' ? 1 : 0); }
            $down = $fault === 'the service is down' || $fault === 'the doctor only says it';
            if ($fault === 'the doctor prints a notice') { echo "Notice: something\n"; }
            if ($has('--json')) { $say(['ok' => true, 'ci_ok' => !$down], $has('--ci') && ($down && $fault !== 'the doctor only says it' || $fault === 'the doctor only ends in it') ? 1 : 0); }
            echo "healthy\n"; exit(0);
        }
        if ($has('--help')) {
            if ($fault === 'help is an error') { exit(1); }
            echo $fault === 'help names nothing' ? "Hello\n" : "Usage: php bin/coa $op\n", str_repeat("  a line\n", $fault === 'help is a manual' ? 80 : 5); exit(0);
        }
        if ($has('--frobnicate') && $fault !== "an unknown flag passes in $op") { $no("«$op» has no flag --frobnicate."); }
        if ($has('--sign=false')) {
            if ($fault === 'sign takes a value') { $say(['ok' => true]); }
            if ($fault === 'a refusal is silent') { exit(1); }
            if ($fault === 'a refusal is a crash') { echo "Fatal error\n"; exit(255); }
            $no('--sign takes no value.');
        }
        if ($op === 'serve') {
            $port = 8000;
            foreach ($args as $i => $arg) {
                if ($arg === '--port') { $port = $fault === 'a value after a space is lost' ? 8000 : $args[$i + 1]; }
                if (str_starts_with($arg, '--port=')) { $port = substr($arg, 7); }
            }
            $say(['ok' => true, 'result' => ['dry_run' => true, 'command' => "php -S 127.0.0.1:$port -t public"]]);
        }
        if ($op === 'foundation:found') {
            if ($fault === 'a rehearsal writes') { file_put_contents("$root/.milpa/foundation.json", '{}'); }
            $domain = $fault === 'a rehearsal forgets' ? null : 'demo';
            $say(['ok' => true, 'result' => ['dry_run' => true, 'would_write' => ['foundation' => ['domain' => $domain, 'objective' => 'other']]]]);
        }
        if ($op === 'http:expose') {
            if ($fault === 'the trial does not boot') { $say(['ok' => true, 'result' => ['would_expose' => ['capabilities'], 'would_boot' => false, 'boot_room' => 'a trial: confined']]); }
            if ($fault === 'the machine cannot confine') { $say(['ok' => true, 'result' => ['would_expose' => ['capabilities'], 'would_boot' => true, 'boot_room' => 'UNCONFINED: no bwrap']]); }
            $say(['ok' => true, 'result' => ['would_expose' => ['capabilities'], 'would_boot' => true, 'boot_room' => 'a trial: confined, no network']]);
        }
        if ($op === 'http:openapi') {
            $config = file_get_contents("$root/config/http.php");
            file_put_contents("$root/config/http.php", str_replace("'openapi' => false", "'openapi' => '/openapi.json'", $config));
            $say(['ok' => true, 'result' => ['openapi' => '/openapi.json', 'house_boots' => true]]);
        }
        if ($op === 'rcread') { $say(['ok' => true, 'result' => ['seen' => $fault === 'coa reads something else' ? 'B' : 'A']]); }
        if ($op === 'rcwrite') {
            if ($fault === 'coa writes unsigned') { touch("$root/rc-written"); $say(['ok' => true]); }
            if ($fault === 'coa says it wrote') { $say(['ok' => true]); }
            $no('This call is not signed.');
        }
        if ($op === 'capabilities:enable') {
            $package = $args[0];
            if (!$has('--sign') || !is_dir((string) getenv('GNUPGHOME'))) { $no('This call is not signed.'); }
            if ($fault === "cannot enable $package") { $no("Composer could not install $package."); }
            if ($fault === 'only an invitation') { $say(['ok' => true, 'result' => ['ok' => true, 'capability' => $package, 'first_passkey' => ['note' => 'private invitation']]]); }
            if ($fault === 'invitation then refusal') { $no('private invitation'); }
            if ($fault === 'truncated invitation') { echo 'private invitation'; exit(0); }
            $composer = json_decode(file_get_contents("$root/composer.json"), true);
            $version = '1.0.0'; $dist = ['type' => 'zip', 'url' => 'https://example.invalid'];
            foreach ($composer['repositories'] as $repository) {
                if (isset($repository['options']['versions'][$package])) { $version = $repository['options']['versions'][$package]; $dist = ['type' => 'path', 'url' => $repository['url']]; }
            }
            if ($fault === 'the published one is installed') { $dist = ['type' => 'zip', 'url' => 'https://example.invalid']; }
            $composer['require'][$package] = '^1.0';
            file_put_contents("$root/composer.json", json_encode($composer));
            $lock = json_decode(file_get_contents("$root/composer.lock"), true);
            if ($fault !== "the lock forgets $package") { $lock['packages'][] = ['name' => $package, 'version' => $version, 'dist' => $dist]; }
            file_put_contents("$root/composer.lock", json_encode($lock));
            file_put_contents("$root/config/plugins.php", "// $package\n", FILE_APPEND);
            if ($dist['type'] === 'path') { @mkdir("$root/vendor/$package", 0777, true); foreach (glob($dist['url'] . '/*') as $file) { copy($file, "$root/vendor/$package/" . basename($file)); } }
            passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/composer") . ' install');
            if ($fault === "enabling $package writes elsewhere") { file_put_contents("$root/src/Leftover.php", "<?php\n"); }
            if ($fault === "enabling $package adds a file to config") { file_put_contents("$root/config/extra.php", "<?php\n"); }
            // The packages landed, and then the declaration, which only a package with something to register has.
            $answer = ['plugins_refused' => $fault === 'a plugin is refused' ? ['Some\\Plugin'] : [], 'composer' => ['house_boots' => $fault !== 'the packages do not boot']];
            if ($package !== 'milpa/roadrunner') { $answer['house_boots'] = $fault !== 'the declaration does not boot'; }
            $say(['ok' => true, 'result' => $answer]);
        }
        $no("Unknown command $op.");
        PHP;

    private const COMPOSER = <<<'PHP'
        <?php
        $root = __DIR__;
        $fault = is_file("$root/.fault") ? trim(file_get_contents("$root/.fault")) : '';
        $lock = json_decode(file_get_contents("$root/composer.lock"), true);
        if ($argv[1] === 'install') {
            if ($fault === 'the way back does not install' && count($argv) > 2) { exit(2); }
            if ($fault === 'the registry is down on the way back' && count($argv) > 2) { exit(100); }
            if ($fault === 'the way back keeps a package' && count($argv) > 2) { exit(0); }
            if ($fault === 'a command stays' && count($argv) > 2) { touch("$root/.came-back"); }
            file_put_contents("$root/vendor/composer/installed.json", json_encode(['packages' => $lock['packages'], 'dev' => true]));
        }
        if ($argv[1] === 'dump-autoload') { exit($fault === 'a class is defined twice' ? 2 : 0); }
        if ($argv[1] === 'require') {
            [$package, $version] = explode(':', end($argv));
            foreach (json_decode(file_get_contents("$root/composer.json"), true)['repositories'] as $repository) {
                if (!isset($repository['options']['versions'][$package])) { continue; }
                $lock['packages'][] = ['name' => $package, 'version' => $version, 'dist' => ['type' => 'path', 'url' => $repository['url']]];
                file_put_contents("$root/composer.lock", json_encode($lock));
                mkdir("$root/vendor/$package", 0777, true);
                foreach (glob($repository['url'] . '/*') as $file) { copy($file, "$root/vendor/$package/" . basename($file)); }
            }
        }
        if (in_array($argv[1], ['test', 'phpstan'], true)) { echo "ran\n"; exit($fault === "composer $argv[1] fails" ? 1 : 0); }
        exit(0);
        PHP;

    private const INDEX = <<<'PHP'
        <?php
        $root = dirname(__DIR__);
        $fault = is_file("$root/.fault") ? trim(file_get_contents("$root/.fault")) : '';
        $http = require "$root/config/http.php";
        $enabled = array_keys(json_decode(file_get_contents("$root/composer.json"), true)['require']);
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $answer = static function (int $status, array $body): never { http_response_code($status); header('Content-Type: application/json'); header('Content-Length: ' . strlen(json_encode($body))); echo json_encode($body); exit; };
        $head = $_SERVER['REQUEST_METHOD'] === 'HEAD';

        foreach (glob("$root/src/Loaded*.php") as $file) { require $file; }
        if ($fault === 'loads change' && random_int(0, 1) === 1) { require "$root/src/Sometimes.php"; }
        if ($fault === 'the house is dark') { http_response_code(404); exit; }
        if ($fault === 'the web dies') { posix_kill(getmypid(), 9); }
        if ($fault === 'another house answers') { header_remove(); }
        if ($head && $path === '/rcread' && $fault === 'a HEAD is not routed') { http_response_code(405); exit; }
        if ($head && $path === '/rcread' && $fault === 'a HEAD says it is empty') { header('Content-Type: application/json'); header('Content-Length: 0'); exit; }
        if ($head && $path !== '/rcread' && $fault === 'a HEAD finds what is missing') { exit; }
        if ($head && $path !== '/rcread' && $fault === 'a HEAD of a missing page says it is empty') { http_response_code(404); header('Content-Length: 0'); exit; }
        if ($path === '/rcread' && in_array('rcread', $http['expose'], true)) {
            if (($_GET['item'] ?? '') === 'fault') {
                $answer(500, $fault === 'a failure leaks' ? ['error' => 'internal_error', 'message' => 'release candidate fixture failure'] : ['error' => 'internal_error', 'reference' => 'abc']);
            }
            $answer(200, ['seen' => $_GET['item'] ?? '']);
        }
        if ($path === '/rcwrite' && in_array('rcwrite', $http['expose'], true)) {
            if (json_decode(file_get_contents('php://input'), true) === null) { $answer($fault === 'truncated JSON is a crash' ? 500 : 400, ['error' => 'invalid_json']); }
            if ($fault === 'the web writes unsigned') { touch("$root/rc-written"); $answer(200, ['recorded' => true]); }
            if ($fault === 'the web says it wrote') { $answer(200, ['recorded' => true]); }
            if ($fault === 'the web refuses after writing') { touch("$root/rc-written"); }
            $answer(403, ['error' => 'operation_refused']);
        }
        if ($path === '/openapi.json' && $http['openapi'] !== false) { $answer(200, ['openapi' => '3.1.0', 'paths' => $fault === 'the document hides a route' ? ['/rcread' => []] : ['/rcread' => [], '/rcwrite' => []]]); }
        if ($path === '/milpa/admin' && (in_array('milpa/admin', $enabled, true) || $fault === 'a route stays')) {
            http_response_code($fault === 'the panel fails' ? 500 : 200); header('Content-Type: text/html'); echo '<!doctype html><title>Panel</title>'; exit;
        }
        http_response_code($fault === 'a missing page is found' ? 200 : 404);
        if ($fault === 'a 404 is empty') { exit; }
        $asked = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'json');
        $json = ($asked && $fault !== 'a 404 is always text') || $fault === 'a 404 is always JSON';
        header('Content-Type: ' . ($json ? 'application/json' : 'text/plain; charset=utf-8'));
        if (!$asked && $fault === 'a 404 is empty for a person') { exit; }
        $where = $fault === 'a 404 repeats the path' ? ' ' . urldecode($_SERVER['REQUEST_URI']) : '';
        echo $json ? json_encode(['error' => 'not_found' . $where, 'status' => 404]) : '404 Not Found' . $where;
        PHP;

    /** @param array<string, string> $local the packages this house takes from a directory, with their version */
    public static function build(string $root, string $fault = '', array $local = []): House
    {
        foreach (['bin', 'public', 'config', 'src', '.milpa', 'vendor/composer', 'storage'] as $directory) {
            mkdir("$root/$directory", 0777, true);
        }
        $repositories = [];
        foreach ($local as $package => $version) {
            $tree = $root . '-dist/' . basename($package);
            mkdir($tree, 0777, true);
            file_put_contents("$tree/composer.json", json_encode(['name' => $package]));
            $repositories[] = ['type' => 'path', 'url' => $tree, 'options' => ['symlink' => false, 'versions' => [$package => $version]]];
        }
        Files::write("$root/composer.json", (string) json_encode(['name' => 'milpa/framework', 'require' => ['php' => '>=8.3'], 'repositories' => $repositories]));
        Files::write("$root/composer.lock", '{"packages":[{"name":"psr/log","version":"3.0.2","dist":{"type":"zip"}}]}');
        Files::write("$root/vendor/composer/installed.json", '{"packages":[{"name":"psr/log","version":"3.0.2","dist":{"type":"zip"}}],"dev":true}');
        Files::write("$root/composer", self::COMPOSER);
        Files::write("$root/bin/coa", self::COA);
        Files::write("$root/public/router.php", "<?php\nrequire __DIR__ . '/index.php';\n");
        Files::write("$root/public/index.php", self::INDEX);
        Files::write("$root/config/operations.php", "<?php\n\nreturn [\n];\n");
        Files::write("$root/config/plugins.php", "<?php\n");
        Files::write("$root/config/http.php", "<?php\n\nreturn [\n    'expose' => [],\n    'openapi' => false,\n];\n");
        Files::write("$root/.milpa/foundation.json", '{"domain":null}');
        self::breakIt($root, $fault);

        return new House($root, [], [\PHP_BINARY, $root . '/composer']);
    }

    /** One fault, from now on. */
    public static function breakIt(string $root, string $fault): void
    {
        Files::write("$root/.fault", $fault);
    }
}
