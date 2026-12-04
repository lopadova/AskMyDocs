<?php

declare(strict_types=1);

use App\Support\AppSettings\AppSettingRegistry;
use App\Support\AppSettings\GlobalSettingRegistry;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\ParserFactory;

require __DIR__.'/../vendor/autoload.php';

chdir(dirname(__DIR__));
$parser = (new ParserFactory)->createForNewestSupportedVersion();
$environment = $configuration = $consumers = $indirect = [];
$global = GlobalSettingRegistry::all();
$tenant = array_column(AppSettingRegistry::all(), null, 'config');
$examples = [];

foreach (file('.env.example', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line => $text) {
    if (preg_match('/^\s*(?:export\s+)?([A-Z][A-Z0-9_]*)\s*=/', $text, $match)) {
        $examples[$match[1]] = $line + 1;
    }
}

function nameOf(mixed $node): ?string
{
    return match (true) {
        $node instanceof Node\Name, $node instanceof Node\Identifier => $node->toString(),
        $node instanceof Scalar\String_ => $node->value,
        default => null,
    };
}

function secretName(string $name): bool
{
    return preg_match('/(?:^|[_.])(?:API[_.]?KEY|PRIVATE[_.]?KEY|PASSWORD|PASSPHRASE|SECRET(?:S)?|CREDENTIAL(?:S)?)(?:$|[_.])|(?:^|[_.])(?:ACCESS[_.]?|AUTH[_.]?|REFRESH[_.]?)?TOKEN$|^(?:APP_KEY|AWS_ACCESS_KEY_ID)$/i', $name) === 1;
}

function safeDefault(?Node $node, string $key): array
{
    if (secretName($key) || str_ends_with($key, '.key')) {
        return ['segreto', 'omesso'];
    }

    return match (true) {
        $node === null => ['non dichiarato', '—'],
        $node instanceof Scalar\Int_ => ['int', (string) $node->value],
        $node instanceof Scalar\Float_ => ['float', (string) $node->value],
        $node instanceof Expr\ConstFetch && in_array(strtolower($node->name->toString()), ['true', 'false', 'null'], true)
            => [strtolower($node->name->toString()) === 'null' ? 'null' : 'bool', strtolower($node->name->toString())],
        $node instanceof Scalar\String_ && (strlen($node->value) > 160 || preg_match('~(?:sk-[a-zA-Z0-9_-]{8}|AIza[a-zA-Z0-9_-]{12}|://[^/]+@|[?&](?:key|token|password)=)~i', $node->value))
            => ['string', 'letterale omesso'],
        $node instanceof Scalar\String_ => ['string', json_encode($node->value, JSON_INVALID_UTF8_SUBSTITUTE)],
        default => ['da verificare', 'espressione'],
    };
}

function walk(Node $node, string $file, ?string $path): void
{
    global $environment, $configuration, $consumers, $indirect;

    $location = $file.':'.$node->getStartLine();
    if ($node instanceof Node\ArrayItem && $path !== null) {
        $name = nameOf($node->key);
        if ($name !== null) {
            $path .= '.'.$name;
            if (! $node->value instanceof Expr\Array_) {
                $configuration[$path]['declarations'][$location] = safeDefault($node->value, $path);
            }
        }
    }

    $access = null;
    $key = null;
    $fallback = null;
    if ($node instanceof Expr\FuncCall) {
        $access = strtolower(ltrim(nameOf($node->name) ?? '', '\\'));
        $key = nameOf($node->args[0]->value ?? null);
        $fallback = $node->args[1]->value ?? null;
        if ($access === 'config' && is_string($key)) {
            $consumers[$key][$location] = true;
        } elseif ($access === 'config' && (! isset($node->args[0]) || $node->args[0]->value instanceof Expr\Array_)) {
            $access = null;
        }
    } elseif ($node instanceof Expr\StaticCall) {
        $class = strtolower(ltrim(nameOf($node->class) ?? '', '\\'));
        $method = strtolower(nameOf($node->name) ?? '');
        if (str_ends_with($class, 'runtimeconfigorigin') && $method === 'capture') {
            $access = 'env';
            $key = nameOf($node->args[2]->value ?? null);
            $fallback = $node->args[3]->value ?? null;
        } elseif ((str_ends_with($class, '\\env') || $class === 'env') && in_array($method, ['get', 'getoption', 'getrepository'], true)) {
            $access = 'env';
            $key = nameOf($node->args[0]->value ?? null);
            $fallback = $node->args[1]->value ?? null;
        } elseif (($class === 'config' || str_ends_with($class, '\\config')) && in_array($method, ['get', 'string', 'integer', 'float', 'boolean', 'array'], true)) {
            $access = 'config';
            $key = nameOf($node->args[0]->value ?? null);
            if ($key !== null) {
                $consumers[$key][$location] = true;
            }
        }
    } elseif ($node instanceof Expr\ArrayDimFetch && $node->var instanceof Expr\Variable && in_array($node->var->name, ['_ENV', '_SERVER'], true)) {
        $access = '$'.$node->var->name;
        $key = nameOf($node->dim);
    } elseif ($node instanceof Expr\MethodCall && in_array(nameOf($node->name), ['get', 'string', 'integer', 'float', 'boolean', 'array', 'value'], true)) {
        $candidate = nameOf($node->args[0]->value ?? null);
        $receiver = $node->var;
        if ($receiver instanceof Expr\StaticCall && strtolower(nameOf($receiver->name) ?? '') === 'getrepository'
            && preg_match('~(?:^|\\\\)Env$~i', nameOf($receiver->class) ?? '')) {
            $access = 'env';
            $key = $candidate;
        }
        if ($candidate !== null && preg_match('/^(?:ai|kb|askmydocs|agent|connectors|eval-harness|realtime-agent|mcp)\./', $candidate)) {
            $consumers[$candidate][$location] = true;
        }
    }

    if (in_array($access, ['env', 'getenv', 'putenv', '$_ENV', '$_SERVER', 'config'], true)) {
        if ($access === 'putenv' && $key !== null) {
            $key = explode('=', $key, 2)[0];
        }
        if ($key === null) {
            $indirect[$access][$location] = true;
        } elseif ($access !== 'config') {
            $environment[$key]['references'][$location] = $access;
            if ($path !== null) {
                $environment[$key]['paths'][$path] = true;
                $configuration[$path]['environment'][$key] = secretName($path) || str_ends_with($path, '.key')
                    ? ['segreto', 'omesso']
                    : safeDefault($fallback, $key);
            }
        }
    }

    foreach ($node->getSubNodeNames() as $property) {
        $children = $node->$property;
        foreach (is_array($children) ? $children : [$children] as $child) {
            if ($child instanceof Node) {
                walk($child, $file, $path);
            }
        }
    }
}

$tracked = array_values(array_filter(explode("\0", shell_exec('git ls-files -z'))));
$files = array_filter($tracked, static fn ($path) => preg_match('~^(?:app|bootstrap|config|database|routes|tests|scripts|frontend|desktop|resources|dev|ops|tools|\.github)/|^[^.][^/]*\.(?:conf|php|ts|js|json|ya?ml|sh)$~', $path));
$packages = array_merge(glob('vendor/padosoft/*'), [
    'vendor/agents-full-duplex/laravel-realtime-agent',
    'vendor/laravel/ai',
    'vendor/laravel/framework',
]);
foreach ($packages as $package) {
    foreach (['config', 'src'] as $folder) {
        // Laravel framework's generic source is infrastructure. Its default
        // config is part of this inventory even if a file is unpublished.
        if ($package === 'vendor/laravel/framework' && $folder === 'src') {
            continue;
        }
        $root = $package.'/'.$folder;
        if (! is_dir($root)) {
            continue;
        }
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }
}

sort($files);
foreach ($files as $file) {
    $text = file_get_contents($file);
    if ($text === false) {
        continue;
    }
    if (str_ends_with($file, '.php') && ! str_ends_with($file, '.blade.php')) {
        try {
            $ast = $parser->parse($text) ?? [];
        } catch (\PhpParser\Error) {
            $indirect['file PHP non analizzato'][$file] = true;
            continue;
        }
        foreach ($ast as $statement) {
            $inConfig = preg_match('~(?:^|/)config/([^/]+)\.php$~', $file, $match) === 1;
            $prefix = $inConfig && $statement instanceof Node\Stmt\Return_ ? $match[1] : null;
            walk($statement, $file, $prefix);
        }
        continue;
    }

    if (! preg_match('/\.(?:blade\.php|[cm]?[jt]sx?|ya?ml|sh|py|rb|pl|rs|json)$/', $file)) {
        continue;
    }
    foreach (explode("\n", $text) as $line => $content) {
        // Scan cross-language configuration references, including Vite,
        // GitHub Actions, Rust and deferred shell expansion.
        preg_match_all('~(?:\b(?:process|import\.meta|env|vars)\.env\.([A-Z][A-Z0-9_]+)|\b(?:env|vars)\.([A-Z][A-Z0-9_]+)|\$\{?([A-Z][A-Z0-9_]+)\b|\b(?:getenv|os\.environ\.get|os\.environ|std::env::var|env!)\s*[(\[]\s*[\x27"]([A-Z][A-Z0-9_]+)|\bprocess\.env\s*\[\s*[\x27"]([A-Z][A-Z0-9_]+))~', $content, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            $key = $match[1] ?? $match[2] ?? $match[3] ?? $match[4] ?? $match[5];
            $environment[$key]['references'][$file.':'.($line + 1)] = 'shell/toolchain';
        }
        if (preg_match_all('~\b(?:config|value)\(\s*[\x27"]([a-z0-9_-]+\.[a-z0-9_.-]+)[\x27"]~i', $content, $matches)) {
            foreach ($matches[1] as $key) {
                $consumers[$key][$file.':'.($line + 1)] = true;
            }
        }
    }
}

function writeTsv(string $file, array $header, iterable $lines): void
{
    $output = fopen($file, 'w');
    fputcsv($output, $header, "\t", '"', '');
    foreach ($lines as $line) {
        $cells = array_map(static fn ($value) => $value === '' ? '—' : $value, $line);
        fputcsv($output, $cells, "\t", '"', '');
    }
    fclose($output);
}

function settingCategory(string $key): string
{
    global $global, $tenant;
    if (isset($global[$key])) {
        return $global[$key]['type'] === 'secret' ? 'segreto globale' : 'runtime globale';
    }
    if (isset($tenant[$key])) {
        return $tenant[$key]['deployOnly'] ? 'deploy' : $tenant[$key]['scope'];
    }
    if (preg_match('/^(?:database\.|app\.(?:env|key|cipher|debug|previous_keys)$|cache\.|session\.|queue\.|filesystems\.|passport\.)/', $key)) {
        return 'bootstrap/deploy';
    }
    if (secretName($key) || str_ends_with($key, '.key')) {
        return 'segreto da verificare';
    }

    return 'da classificare';
}

ksort($environment);
ksort($configuration);
ksort($indirect);

$folder = 'storage/app/runtime-settings-inventory';
if (! is_dir($folder)) {
    mkdir($folder, recursive: true);
}

function configRows(): iterable
{
    global $configuration, $consumers, $global, $tenant;
    foreach ($configuration as $key => $record) {
        $declarations = $record['declarations'] ?? [];
        $sources = $record['environment'] ?? [];
        $defaults = $sources === [] ? $declarations : $sources;
        $locations = $consumers[$key] ?? [];
        $parent = $key;
        while (($dot = strrpos($parent, '.')) !== false) {
            $parent = substr($parent, 0, $dot);
            $locations += $consumers[$parent] ?? [];
        }
        $descriptor = $global[$key] ?? $tenant[$key] ?? [];
        yield [
            $key, settingCategory($key), implode(', ', array_keys($sources)),
            implode(' | ', array_unique(array_map(static fn ($entry) => implode(' = ', $entry), $defaults))),
            implode(', ', array_keys($declarations)),
            implode(', ', array_keys($locations)),
            $descriptor['type'] ?? '',
            isset($descriptor['min'], $descriptor['max']) ? $descriptor['min'].'–'.$descriptor['max'] : '',
            isset($global[$key]) ? 'capitolo Tranche runtime' : (isset($tenant[$key]) ? 'AppSettingRegistry' : 'da verificare'),
        ];
    }
}

writeTsv($folder.'/config.tsv', ['chiave config', 'categoria', 'ENV', 'tipo/default dichiarato', 'dichiarazioni', 'letture statiche (anche del blocco padre)', 'tipo validato', 'range DB', 'revisione'], configRows());
writeTsv($folder.'/env.tsv', ['chiave ENV', 'in .env.example', 'percorsi config statici', 'riferimenti diretti'], (static function (): iterable {
    global $environment, $examples;
    foreach ($environment + array_fill_keys(array_diff(array_keys($examples), array_keys($environment)), []) as $key => $record) {
        yield [$key, isset($examples[$key]) ? '.env.example:'.$examples[$key] : '', implode(', ', array_keys($record['paths'] ?? [])),
            implode(', ', array_map(static fn ($loc, $method) => $loc.' ('.$method.')', array_keys($record['references'] ?? []), array_values($record['references'] ?? [])))];
    }
})());
writeTsv($folder.'/indiretti.tsv', ['accesso dinamico o analisi incompleta', 'riferimento'], (static function (): iterable {
    global $indirect;
    foreach ($indirect as $type => $references) {
        foreach (array_keys($references) as $reference) {
            yield [$type, $reference];
        }
    }
})());

printf("%d chiavi config, %d nomi ENV, %d tipi di accesso indiretto\n", count($configuration), count($environment + $examples), count($indirect));
