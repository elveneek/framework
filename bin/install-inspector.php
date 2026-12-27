<?php

declare(strict_types=1);

// Called by the project's Composer scripts, never by a web request or a worker.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

const VERSION = '6.10.6';
const RELEASES = [
    'centrifugo.exe' => ['windows_amd64.zip', '8596a60f07bc72b9b4a63c3bbef4de856a713306c9f789d2721e40854680cbfc',
        'f1043dffe13eb0d4aa4a714bac49e927d3f9bfbc4c4a8eb19ae885c223153e6c'],
    'centrifugo' => ['linux_amd64.tar.gz', 'c268d2a0afd5e9633aa48e460346c33b50d99a066d803bc79ba0eec8209fc26d',
        'c49201035a0ebdcd29d2ee916175bb2c2a2c9b10e221ca55dfd708b38f59a42c'],
];

function fetchArchive(string $url, string $file): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        // Use the Windows trust store even on PHP installations without a CA bundle.
        $process = proc_open(['curl.exe', '-fsSL', '--proto', '=https', '--proto-redir', '=https',
            '--retry', '2', '--max-time', '120', '-o', $file, $url], [], $pipes);
        if ($process && proc_close($process) === 0) {
            return;
        }
    }
    if (!copy($url, $file, stream_context_create(['http' => ['timeout' => 120, 'user_agent' => 'Elveneek Inspector']]))) {
        throw new RuntimeException("Cannot download $url");
    }
}

function installBinary(string $dir, string $name, string $archive, string $checksum, string $binaryHash): void
{
    $target = "$dir/$name";
    if (is_file($target) && hash_file('sha256', $target) === $binaryHash) {
        if (PHP_OS_FAMILY !== 'Windows' && $name === 'centrifugo' && !is_executable($target)) {
            chmod($target, 0755);
        }
        return;
    }
    $url = 'https://github.com/centrifugal/centrifugo/releases/download/v' . VERSION . '/centrifugo_' . VERSION . "_$archive";
    $temp = $dir . '/' . bin2hex(random_bytes(8));
    $file = $temp . '-' . $archive;
    try {
        echo "Downloading Centrifugo ", VERSION, " ($archive)\n";
        fetchArchive($url, $file);
        if (hash_file('sha256', $file) !== $checksum) {
            throw new RuntimeException("Checksum mismatch for $archive");
        }
        // Only extract the executable, never unpack arbitrary archive paths into the project.
        $source = new PharData($file);
        if (!isset($source[$name]) || !copy($source[$name]->getPathname(), $temp)) {
            throw new RuntimeException("Cannot extract $name");
        }
        unset($source);
        if (hash_file('sha256', $temp) !== $binaryHash || !chmod($temp, 0755) || !rename($temp, $target)) {
            throw new RuntimeException("Cannot install $name. Stop RoadRunner before upgrading.");
        }
    } finally {
        unset($source);
        foreach ([$file, $temp] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

umask(0077);
$dir = getcwd() . '/.inspector';
if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
    throw new RuntimeException("Cannot create $dir");
}
$lock = fopen("$dir/install.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX)) {
    throw new RuntimeException('Cannot lock Inspector installation');
}
foreach (RELEASES as $name => $release) {
    installBinary($dir, $name, ...$release);
}
$config = "$dir/config.json";
if (!is_file($config)) {
    $data = [
        'http_server' => [
            'address' => '127.0.0.1', 'port' => '8081',
            'internal_address' => '127.0.0.1', 'internal_port' => '8082',
        ],
        'client' => [
            'token' => ['hmac_secret_key' => bin2hex(random_bytes(32))],
            'allowed_origins' => ['http://localhost:8080', 'http://127.0.0.1:8080'],
        ],
        'http_api' => ['key' => bin2hex(random_bytes(32))],
        'uni_websocket' => ['enabled' => true],
        'websocket' => ['disabled' => true],
        'channel' => ['without_namespace' => ['presence' => true]],
    ];
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents("$config.tmp", $json) !== strlen($json) || !rename("$config.tmp", $config)) {
        throw new RuntimeException('Cannot write Centrifugo configuration');
    }
}
fclose($lock);
echo "Inspector ready. Start RoadRunner with rr serve.\n";
