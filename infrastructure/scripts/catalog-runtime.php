<?php

declare(strict_types=1);
use Symfony\Component\Process\Process;

// Called only by the pinned NAS/staging release helper after environment isolation checks.
function catalogRuntimePaths(string $root): array
{
    syncGuard(in_array($root, ['/var/www/html', '/home/szeganet/preorder-staging-releases/20261029-561a247'], true), 'Unknown catalogue runtime root');

    return ['base' => $root.'/storage/app/private/catalog-runtime',
        'python' => $root.'/storage/app/private/catalog-runtime/venv/bin/python'];
}

function catalogRuntimeCommand(array $command, string $root, string $log, int $timeout = 240): string
{
    $process = new Process($command, $root);
    $process->setTimeout($timeout)->run();
    file_put_contents($log, $process->getOutput()."\n".$process->getErrorOutput());
    chmod($log, 0600);
    syncGuard($process->isSuccessful(), 'Catalogue preparation command failed; inspect private log '.basename($log));

    return trim($process->getOutput());
}

function catalogRuntimeFetch(string $url, int $limit): string
{
    syncGuard((bool) preg_match('~^https://(?:pypi\.org/pypi/|files\.pythonhosted\.org/packages/)[a-zA-Z0-9_./%-]+$~D', $url), 'Unapproved package URL');
    $context = stream_context_create(['http' => ['timeout' => 60, 'follow_location' => 0],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $file = fopen($url, 'rb', false, $context);
    syncGuard($file !== false, 'Package download failed');
    try {
        $data = stream_get_contents($file, $limit + 1);
    } finally {
        fclose($file);
    }
    syncGuard(is_string($data) && strlen($data) <= $limit, 'Oversized package download');

    return $data;
}

function catalogRuntimeCronLine(string $root): string
{
    $paths = catalogRuntimePaths($root);
    syncGuard($root !== '/var/www/html', 'NAS requires its separately created non-root container');

    return '* * * * * /usr/bin/flock -n '.$paths['base'].'/worker.lock /bin/sh '.$paths['base'].'/worker.sh >> '.$paths['base'].'/worker.log 2>&1 # preorder-catalog-staging';
}

function catalogRuntimeCronRead(): string
{
    $process = new Process(['/usr/bin/crontab', '-l']);
    $process->setTimeout(15)->run();
    syncGuard($process->isSuccessful() || ($process->getExitCode() === 1 && trim($process->getOutput()) === ''), 'Cannot read existing crontab');

    return $process->getOutput();
}

function catalogRuntimePrepare(string $root, bool $nas): array
{
    $paths = catalogRuntimePaths($root);
    syncGuard(! is_link($paths['base']), 'Runtime directory must not be a symlink');
    if (! is_dir($paths['base'])) {
        syncGuard(mkdir($paths['base'], 0750, true), 'Cannot create private runtime directory');
    }
    $lock = fopen($paths['base'].'/prepare.lock', 'c');
    syncGuard($lock !== false && flock($lock, LOCK_EX | LOCK_NB), 'Runtime preparation already running');
    try {
        $audit = $paths['base'].'/prepare-'.gmdate('YmdTHisZ').'-'.bin2hex(random_bytes(3));
        syncGuard(mkdir($audit, 0700), 'Cannot create runtime audit');
        $python = $nas ? '/usr/bin/python3' : '/opt/alt/python311/bin/python3.11';
        syncGuard(is_executable($python), 'Supported Python interpreter missing');
        $version = catalogRuntimeCommand([$python, '-c', 'import sys; print("%d.%d"%sys.version_info[:2])'], $root, $audit.'/python-version.log');
        syncGuard(version_compare($version, '3.11', '>='), 'Python 3.11 or newer is required');
        if (! is_file($paths['base'].'/venv/pyvenv.cfg')) {
            syncGuard(! file_exists($paths['base'].'/venv'), 'Unexpected existing venv path');
            catalogRuntimeCommand([$python, '-m', 'venv', '--without-pip', $paths['base'].'/venv'], $root, $audit.'/venv.log');
        }
        syncGuard(is_executable($paths['python']), 'Virtual environment is not executable');
        // Bootstrap pip from a specific, SHA256-verified official wheel, not a remote shell script.
        $metadata = json_decode(catalogRuntimeFetch('https://pypi.org/pypi/pip/26.3/json', 5000000), true, flags: JSON_THROW_ON_ERROR);
        $wheel = null;
        foreach ($metadata['urls'] as $candidate) {
            if ($candidate['filename'] === 'pip-26.3-py3-none-any.whl') {
                $wheel = $candidate;
            }
        }
        syncGuard($wheel !== null, 'Approved pip wheel not found');
        $bytes = catalogRuntimeFetch($wheel['url'], 20000000);
        syncGuard(hash('sha256', $bytes) === $wheel['digests']['sha256'], 'pip wheel checksum mismatch');
        $wheelPath = $audit.'/pip.whl';
        syncWrite($wheelPath, $bytes);
        $zip = new ZipArchive;
        syncGuard($zip->open($wheelPath) === true, 'Invalid pip wheel');
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            syncGuard(! str_contains($name, '..') && ! str_starts_with($name, '/') && ! str_contains($name, '\\'), 'Invalid pip wheel entry');
        }
        syncGuard($zip->extractTo($audit.'/pip-bootstrap'), 'Cannot extract pip wheel');
        $zip->close();
        $bootstrap = 'import sys; sys.path.insert(0,sys.argv[1]); from pip._internal.cli.main import main; raise SystemExit(main(sys.argv[2:]))';
        catalogRuntimeCommand([$python, '-c', $bootstrap, $audit.'/pip-bootstrap', '--isolated', '--python', $paths['python'],
            'install', '--only-binary=:all:', '--no-deps', '--no-cache-dir', '--no-input', '--disable-pip-version-check',
            '--index-url', 'https://pypi.org/simple', '--report', $audit.'/packages.json', 'pypdfium2==5.14.0', 'Pillow==13.0.0'],
            $root, $audit.'/packages.log');
        $probe = 'import json,importlib.metadata,pypdfium2,PIL; print(json.dumps({"pdfium":importlib.metadata.version("pypdfium2"),"pillow":importlib.metadata.version("Pillow")}))';
        $result = json_decode(catalogRuntimeCommand([$paths['python'], '-c', $probe], $root, $audit.'/imports.log'), true, flags: JSON_THROW_ON_ERROR);
        syncGuard($result === ['pdfium' => '5.14.0', 'pillow' => '13.0.0'], 'Unexpected Python packages');
        $outputDirs = [$root.'/storage/app/private/catalog-processing', $paths['base'].'/probes',
            $root.'/public/catalog-pages', $root.'/public/product-images', $root.'/public/catalogs'];
        $beforePermissions = [];
        foreach ($outputDirs as $dir) {
            syncGuard(! is_link($dir), 'Output directory symlink requires manual review');
            $beforePermissions[$dir] = is_dir($dir) ? ['uid' => fileowner($dir), 'gid' => filegroup($dir), 'mode' => fileperms($dir) & 0777] : null;
            if (! is_dir($dir)) {
                syncGuard(mkdir($dir, str_contains($dir, '/public/') ? 0755 : 0750, true), 'Cannot create output directory');
            }
        }
        syncWrite($audit.'/directory-permissions-before.json', json_encode($beforePermissions, JSON_THROW_ON_ERROR));
        // Only the specific site's upload limits change; do not touch .env or .htaccess.
        $ini = $root.'/public/.user.ini';
        syncGuard(! is_link($ini), 'user.ini symlink requires review');
        $oldIni = is_file($ini) ? file_get_contents($ini) : '';
        syncWrite($audit.'/user.ini.before', $oldIni);
        $block = "; preorder-catalog-upload\nupload_max_filesize=256M\npost_max_size=256M\n; end-preorder-catalog-upload\n";
        if (! str_contains($oldIni, '; preorder-catalog-upload')) {
            syncGuard(file_put_contents($ini, rtrim($oldIni)."\n".$block) !== false, 'Cannot write upload settings');
            chmod($ini, 0644);
        } else {
            syncGuard(str_contains(str_replace("\r\n", "\n", $oldIni), $block), 'Existing catalogue upload settings differ');
        }
        if (! $nas) {
            $script = "#!/bin/sh\nset -eu\ntest -f ".$paths['base']."/worker-ready || exit 0\ncd ".$root."\nexec /opt/alt/php83/usr/bin/php artisan queue:work catalog_processing --queue=catalog-processing --stop-when-empty --max-time=240 --timeout=1200 --tries=1 --sleep=3 --no-interaction\n";
            $scriptPath = $paths['base'].'/worker.sh';
            if (is_file($scriptPath)) {
                syncGuard(file_get_contents($scriptPath) === $script, 'Existing worker launcher differs');
            } else {
                syncWrite($scriptPath, $script);
                chmod($scriptPath, 0700);
            }
            $cron = catalogRuntimeCronRead();
            syncWrite($audit.'/crontab.before', $cron);
            $line = catalogRuntimeCronLine($root);
            if (! str_contains($cron, '# preorder-catalog-staging')) {
                syncGuard(catalogRuntimeCronRead() === $cron, 'Crontab changed during preparation');
                $process = new Process(['/usr/bin/crontab', '-']);
                $process->setInput(rtrim($cron)."\n".$line."\n")->setTimeout(15)->run();
                syncGuard($process->isSuccessful() && str_contains(catalogRuntimeCronRead(), $line), 'Cannot install isolated staging cron');
            } else {
                syncGuard(str_contains($cron, $line), 'Existing catalogue cron differs');
            }
        } else {
            $web = posix_getpwnam('www-data');
            syncGuard($web !== false && $web['uid'] !== 0, 'Missing non-root web user');
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($paths['base'], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
                if ($file->isLink()) {
                    continue; // Never chown/chmod a system Python through a venv symlink.
                }
                chown($file->getPathname(), $web['uid']);
                chgrp($file->getPathname(), $web['gid']);
                chmod($file->getPathname(), $file->isDir() || $file->isExecutable() ? 0750 : 0640);
            }
            chown($paths['base'], $web['uid']);
            chgrp($paths['base'], $web['gid']);
            chmod($paths['base'], 0750);
            foreach ($outputDirs as $dir) {
                chgrp($dir, $web['gid']);
                chmod($dir, (fileperms($dir) & 0777) | 0070);
            }
        }
        $result += ['python' => $paths['python'], 'target' => $nas ? 'Nas' : 'Staging', 'audit' => $audit, 'prepared_at' => gmdate('c')];
        file_put_contents($paths['base'].'/prepared.json', json_encode($result, JSON_THROW_ON_ERROR));
        chmod($paths['base'].'/prepared.json', 0640);
        if ($nas) {
            chown($paths['base'].'/prepared.json', $web['uid']);
            chgrp($paths['base'].'/prepared.json', $web['gid']);
        }

        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function catalogRuntimeCheck(string $root): array
{
    $paths = catalogRuntimePaths($root);
    syncGuard(is_file($paths['base'].'/prepared.json') && is_executable($paths['python']), 'Catalogue runtime must be prepared first');
    $result = json_decode(file_get_contents($paths['base'].'/prepared.json'), true, flags: JSON_THROW_ON_ERROR);
    syncGuard($result['python'] === $paths['python'] && $result['pdfium'] === '5.14.0' && $result['pillow'] === '13.0.0', 'Catalogue runtime proof does not match');

    return $result;
}
