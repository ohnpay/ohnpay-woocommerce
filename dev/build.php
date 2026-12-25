<?php

/**
 * Put the plugin's own files and the SDK in a zip. Run by dev/build.sh.
 *
 * The SDK goes to vendor/ohnpay-php, and from `OhnPay\` to `OhnPay\WooCommerce\Sdk\`. WordPress loads every
 * plugin into one process, so another plugin with another version of the SDK would
 * otherwise decide which one this plugin gets.
 *
 * Usage: php build.php <plugin folder> <output folder>
 */

declare(strict_types=1);

const SLUG = 'ohnpay-for-woocommerce';
const SDK_NAMESPACE = 'OhnPay\\WooCommerce\\Sdk';
const PLUGIN_FILES = ['ohnpay-for-woocommerce.php', 'uninstall.php', 'readme.txt', 'LICENSE', 'assets', 'languages', 'src'];

[, $plugin, $output] = $argv;
$sdk = "{$plugin}/vendor/ohnpay/ohnpay-php";
$build = sys_get_temp_dir() . '/' . SLUG;
$bundled = "{$build}/vendor/ohnpay-php";

is_dir($sdk) || fail('Run `composer install` first: the SDK is not in vendor/');
checkVersions($plugin);

mkdir($build);
foreach (PLUGIN_FILES as $file) {
    copyInto("{$plugin}/{$file}", "{$build}/{$file}");
}
mkdir("{$build}/vendor");
mkdir($bundled);
copyInto("{$sdk}/src", "{$bundled}/src");
copyInto("{$sdk}/LICENSE", "{$bundled}/LICENSE");
// The plugin always sends through WordPress (WordPressTransport), never with cURL itself.
unlink("{$bundled}/src/Http/CurlTransport.php");

foreach (filesIn($build) as $file) {
    if (substr($file, -4) === '.php') {
        file_put_contents($file, prefixSdk((string) file_get_contents($file), $file));
    }
}

// An autoloader for the plugin and the SDK: no other package, so nothing else to ship.
file_put_contents("{$build}/composer.json", json_encode([
    'name' => 'ohnpay/' . SLUG,
    'config' => ['autoloader-suffix' => 'OhnPayForWooCommerce'],
    'autoload' => [
        'psr-4' => [
            'OhnPay\\WooCommerce\\' => 'src/',
            SDK_NAMESPACE . '\\' => 'vendor/ohnpay-php/src/',
        ],
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
passthru('composer dump-autoload --no-dev --classmap-authoritative --no-interaction --quiet --working-dir=' . escapeshellarg($build), $failed);
$failed === 0 || fail('Composer could not write the autoloader');

checkNoKeys($build);

$zip = new ZipArchive();
$zip->open("{$output}/" . SLUG . '.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) === true || fail('Cannot write the zip');
foreach (filesIn($build) as $file) {
    $zip->addFile($file, SLUG . substr($file, strlen($build)));
}
$zip->close() || fail('Cannot write the zip');

/** Rewrite each name of the SDK in a file, in code and in comments. The plugin's own names stay. */
function prefixSdk(string $code, string $file): string
{
    $result = '';
    $isNamespace = false;

    foreach (PhpToken::tokenize($code) as $token) {
        $text = $token->text;

        if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_DOC_COMMENT, T_COMMENT])) {
            $text = (string) preg_replace('/(?<![\w\\\\])(\\\\?)OhnPay\\\\(?!WooCommerce\b)/', '$1' . addslashes(SDK_NAMESPACE) . '\\\\', $text);
        } elseif ($isNamespace && $token->is(T_STRING) && $text === 'OhnPay') {
            $text = SDK_NAMESPACE;
        } elseif ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && preg_match('/OhnPay\\\\+(?!WooCommerce)[A-Z]/', $text) === 1) {
            fail("{$file}:{$token->line} names an SDK class in a string, which this script does not rewrite");
        }

        if (!$token->isIgnorable()) {
            $isNamespace = $token->is(T_NAMESPACE);
        }
        $result .= $text;
    }

    return $result;
}

/** No API key, of Sandbox or Live, ever ships. Names the place and not the key, as CI logs are public. */
function checkNoKeys(string $build): void
{
    foreach (filesIn($build) as $file) {
        foreach (explode("\n", (string) file_get_contents($file)) as $index => $line) {
            if (preg_match('/(?<![A-Za-z0-9])(?:live|test)_[A-Za-z0-9_-]{12,}/', $line) === 1) {
                fail(substr($file, strlen($build) + 1) . ':' . ($index + 1) . ' has what looks like an OhnPay API key');
            }
        }
    }
}

/** The version is written in three places, and WordPress reads two of them. */
function checkVersions(string $plugin): void
{
    $versions = [];
    foreach ([
        'ohnpay-for-woocommerce.php' => '/^ \* Version: (\S+)$/m',
        'readme.txt' => '/^Stable tag: (\S+)$/m',
        'src/Plugin.php' => "/VERSION = '([^']+)'/",
    ] as $file => $pattern) {
        preg_match($pattern, (string) file_get_contents("{$plugin}/{$file}"), $match) === 1 || fail("No version in {$file}");
        $versions[] = $match[1];
    }

    count(array_unique($versions)) === 1 || fail('The plugin header, readme.txt and Plugin::VERSION differ: ' . implode(', ', $versions));
}

function copyInto(string $from, string $to): void
{
    if (!is_dir($from)) {
        copy($from, $to) || fail("Cannot copy {$from}");

        return;
    }

    mkdir($to);
    foreach (array_diff((array) scandir($from), ['.', '..']) as $name) {
        copyInto("{$from}/{$name}", "{$to}/{$name}");
    }
}

/** @return list<string> */
function filesIn(string $folder): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = $file->getPathname();
    }
    sort($files);

    return $files;
}

/** @return never */
function fail(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
