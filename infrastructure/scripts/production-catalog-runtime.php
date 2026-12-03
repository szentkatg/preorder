<?php

use Symfony\Component\Process\Process;

// Production-only preparation. The NAS/staging runtime target map remains unchanged.
function productionCatalogPaths(string $root): array
{
    syncGuard($root === '/home/szeganet/preorder-production-git', 'Unexpected production catalogue root');

    return ['base' => $root.'/storage/app/private/catalog-runtime', 'python' => $root.'/storage/app/private/catalog-runtime/venv/bin/python'];
}

function productionCatalogCronLine(string $root): string
{
    $paths = productionCatalogPaths($root);

    return '* * * * * /usr/bin/flock -n '.$paths['base'].'/worker.lock /bin/sh '.$paths['base'].'/worker.sh >> '.$paths['base'].'/worker.log 2>&1 # preorder-catalog-production';
}

function productionCatalogPrepare(string $root, string $stage): array
{
    $paths = productionCatalogPaths($root);
    syncGuard(realpath($root) === $root && ! is_link($root), 'Production runtime root must be canonical');
    syncGuard($stage === '/home/szeganet/preorder-staging-releases/20261029-561a247', 'Unexpected package source');
    $source = catalogRuntimeCheck($stage);
    syncGuard(function_exists('posix_geteuid') && posix_geteuid() !== 0, 'Production worker must be non-root');
    syncGuard(is_executable('/opt/alt/python311/bin/python3.11') && is_executable('/usr/bin/flock') && is_executable('/usr/bin/crontab'), 'Production catalogue prerequisites missing');
    syncGuard(! is_link($paths['base']), 'Unexpected runtime symlink');
    if (! is_dir($paths['base'])) {
        syncGuard(mkdir($paths['base'], 0750, true), 'Cannot create private production runtime');
    }
    $lock = fopen($paths['base'].'/prepare.lock', 'c');
    syncGuard($lock !== false && flock($lock, LOCK_EX | LOCK_NB), 'Production runtime preparation already running');
    try {
        $audit = $paths['base'].'/prepare-'.gmdate('YmdTHisZ').'-'.bin2hex(random_bytes(3));
        syncGuard(mkdir($audit, 0700), 'Cannot create private production runtime audit');
        if (! is_file($paths['base'].'/venv/pyvenv.cfg')) {
            syncGuard(! file_exists($paths['base'].'/venv'), 'Unknown existing production venv');
            catalogRuntimeCommand(['/opt/alt/python311/bin/python3.11', '-m', 'venv', '--without-pip', $paths['base'].'/venv'], $root, $audit.'/venv.log');
        }
        $destination = catalogRuntimeCommand([$paths['python'], '-c', 'import sysconfig; print(sysconfig.get_path("purelib"))'], $root, $audit.'/destination.log');
        syncGuard(str_starts_with($destination, $paths['base'].'/venv/'), 'Unexpected Python package destination');
        // Copy only the exact tested distributions, checking every RECORD SHA256.
        // No pip/network access, no system Python change and no copying of business files.
        $copy = <<<'PY'
import base64, hashlib, importlib.metadata as md, json, pathlib, sys, sysconfig
source = pathlib.Path(sysconfig.get_path('purelib')).resolve()
target = pathlib.Path(sys.argv[1]).resolve()
assert str(target).startswith('/home/szeganet/preorder-production-git/storage/app/private/catalog-runtime/venv/')
files, total = [], 0
for name, version in [('pypdfium2', '5.14.0'), ('Pillow', '13.0.0')]:
    dist = md.distribution(name)
    assert dist.version == version
    for entry in dist.files:
        rel = pathlib.PurePosixPath(str(entry))
        if '..' in rel.parts or rel.is_absolute() or rel.suffix == '.pyc':
            continue
        src = pathlib.Path(dist.locate_file(entry)).resolve()
        src.relative_to(source)
        dst = target.joinpath(*rel.parts)
        dst.resolve().relative_to(target)
        data = src.read_bytes()
        digest = hashlib.sha256(data).digest()
        if entry.hash:
            assert entry.hash.mode == 'sha256'
            assert base64.urlsafe_b64encode(digest).rstrip(b'=').decode() == entry.hash.value
        else:
            assert rel.name == 'RECORD'
        assert not dst.is_symlink()
        if dst.exists():
            assert dst.read_bytes() == data
        else:
            dst.parent.mkdir(parents=True, exist_ok=True)
            with dst.open('xb') as f:
                f.write(data)
        assert hashlib.sha256(dst.read_bytes()).digest() == digest
        files.append([str(rel), digest.hex()])
        total += len(data)
assert files
print(json.dumps({'files':len(files), 'bytes':total, 'manifest_sha256':hashlib.sha256(json.dumps(sorted(files)).encode()).hexdigest()}))
PY;
        $copied = json_decode(catalogRuntimeCommand([$source['python'], '-c', $copy, $destination], $root, $audit.'/copy-packages.log'), true, flags: JSON_THROW_ON_ERROR);
        $probe = 'import json,importlib.metadata as m,pypdfium2,PIL; print(json.dumps({"pdfium":m.version("pypdfium2"),"pillow":m.version("Pillow")}))';
        $result = json_decode(catalogRuntimeCommand([$paths['python'], '-c', $probe], $root, $audit.'/imports.log'), true, flags: JSON_THROW_ON_ERROR);
        syncGuard($result === ['pdfium' => '5.14.0', 'pillow' => '13.0.0'], 'Unexpected production Python packages');
        $directories = [$paths['base'].'/probes', $root.'/storage/app/private/catalog-processing',
            $root.'/public/catalog-pages', $root.'/public/product-images', $root.'/public/catalogs'];
        $before = [];
        foreach ($directories as $directory) {
            syncGuard(! is_link($directory), 'Production output symlink needs separate review');
            $before[$directory] = is_dir($directory) ? ['uid' => fileowner($directory), 'mode' => fileperms($directory) & 0777] : null;
            if (! is_dir($directory)) {
                syncGuard(mkdir($directory, str_contains($directory, '/public/') ? 0755 : 0750, true), 'Cannot create production output directory');
            }
            syncGuard(is_writable($directory), 'Production output is not writable');
        }
        syncWrite($audit.'/directory-permissions-before.json', json_encode($before, JSON_THROW_ON_ERROR));
        $script = "#!/bin/sh\nset -eu\ntest -f ".$paths['base']."/worker-ready || exit 0\ncd ".$root."\nexec /opt/alt/php83/usr/bin/php artisan queue:work catalog_processing --queue=catalog-processing --stop-when-empty --max-time=240 --timeout=1200 --tries=1 --sleep=3 --no-interaction\n";
        $launcher = $paths['base'].'/worker.sh';
        if (is_file($launcher)) {
            syncGuard(! is_link($launcher) && file_get_contents($launcher) === $script, 'Production worker launcher differs');
        } else {
            syncWrite($launcher, $script);
        }
        $cron = catalogRuntimeCronRead();
        syncWrite($audit.'/crontab.before', $cron);
        $line = productionCatalogCronLine($root);
        if (! str_contains($cron, '# preorder-catalog-production')) {
            syncGuard(catalogRuntimeCronRead() === $cron, 'Crontab changed during production preparation');
            $process = new Process(['/usr/bin/crontab', '-']);
            $process->setInput(rtrim($cron)."\n".$line."\n")->setTimeout(15)->run();
            syncGuard($process->isSuccessful() && str_contains(catalogRuntimeCronRead(), $line), 'Cannot install isolated production cron');
        } else {
            syncGuard(str_contains($cron, $line), 'Production catalogue cron differs');
        }
        $result += ['python' => $paths['python'], 'target' => 'Production', 'source' => $stage,
            'package_copy' => $copied, 'audit' => $audit, 'prepared_at' => gmdate('c')];
        file_put_contents($paths['base'].'/prepared.json', json_encode($result, JSON_THROW_ON_ERROR), LOCK_EX);
        chmod($paths['base'].'/prepared.json', 0640);

        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function productionCatalogCheck(string $root): array
{
    $paths = productionCatalogPaths($root);
    syncGuard(is_file($paths['base'].'/prepared.json') && is_executable($paths['python']), 'Production catalogue runtime needs preparation');
    $result = json_decode(file_get_contents($paths['base'].'/prepared.json'), true, flags: JSON_THROW_ON_ERROR);
    syncGuard($result['target'] === 'Production' && $result['python'] === $paths['python']
        && $result['pdfium'] === '5.14.0' && $result['pillow'] === '13.0.0', 'Unexpected production catalogue runtime proof');

    return $result;
}
