<?php

/**
 * Writes a dump of the configured database to the given directory. The
 * password is passed through the environment, never on the command line.
 *
 *   php scripts/backup-database.php /path/to/backups
 */

use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$directory = $argv[1] ?? exit("Usage: backup-database.php <directory>\n");
is_dir($directory) || mkdir($directory, 0700, true);

$config = config('database.connections.'.config('database.default'));
$file = $directory.'/db-'.date('Ymd-His');
umask(0077);

// MariaDB ships "mariadb-dump"; "mysqldump" is only an optional compatibility link there.
$onPath = fn (string $name): bool => array_filter(
    explode(PATH_SEPARATOR, (string) getenv('PATH')),
    fn (string $path): bool => is_executable($path.DIRECTORY_SEPARATOR.$name),
) !== [];
$dump = $config['driver'] === 'mariadb' && $onPath('mariadb-dump') ? 'mariadb-dump' : 'mysqldump';

[$command, $environment, $target] = match ($config['driver']) {
    'sqlite' => [null, [], $file.'.sqlite'],
    'mysql', 'mariadb' => [
        [$dump, '--single-transaction', '--no-tablespaces', '--host='.$config['host'], '--port='.$config['port'], '--user='.$config['username'], $config['database']],
        ['MYSQL_PWD' => (string) $config['password']],
        $file.'.sql',
    ],
    'pgsql' => [
        ['pg_dump', '--host='.$config['host'], '--port='.$config['port'], '--username='.$config['username'], $config['database']],
        ['PGPASSWORD' => (string) $config['password']],
        $file.'.sql',
    ],
    default => exit("Unsupported database driver.\n"),
};

if ($command === null) {
    exit(copy($config['database'], $target) ? 0 : 1);
}

$process = proc_open($command, [1 => ['file', $target, 'w'], 2 => STDERR], $pipes, null, $environment + getenv());
$status = proc_close($process);

if ($status !== 0) {
    @unlink($target);
}

exit($status);
