<?php
declare(strict_types=1);

/*
 * Database backups made from the app: manual, automatic (once a day, on the first
 * visit after 24 h) and a safety copy taken before every restore.
 * Files live in data/backups (blocked from the web like data/) and are only
 * reachable through the ADMIN-only download route.
 */

const BACKUP_KEEP_AUTO = 14;
const BACKUP_KEEP_BEFORE_RESTORE = 10;
const BACKUP_KINDS = ['manual' => 'Manual', 'auto' => 'Automática', 'antes-restauro' => 'Antes de restaurar'];

function backup_dir(): string
{
    $dir = dirname(DB_FILE) . DIRECTORY_SEPARATOR . 'backups';
    if (! is_dir($dir)) mkdir($dir, 0700, true);
    if (! is_file($dir . '/.htaccess')) file_put_contents($dir . '/.htaccess', "Require all denied\n");
    if (! is_file($dir . '/index.html')) file_put_contents($dir . '/index.html', '');
    return $dir;
}

/** Only names this module creates are accepted, so a request can never point elsewhere. */
function backup_valid_name(string $name): bool
{
    return (bool) preg_match('/^care4all-\d{8}-\d{6}-(manual|auto|antes-restauro)\.sqlite$/D', $name);
}

function backup_can_restore(): bool
{
    return class_exists('SQLite3') && method_exists('SQLite3', 'backup');
}

/** Consistent copy of the live database (includes data still in the WAL), checked with integrity_check. */
function backup_create(string $kind = 'manual'): string
{
    if (! isset(BACKUP_KINDS[$kind])) throw new InvalidArgumentException('Tipo de cópia inválido.');
    $dir = backup_dir();
    $stamp = date('Ymd-His');
    $name = 'care4all-' . $stamp . '-' . $kind . '.sqlite';
    for ($i = 1; file_exists($dir . '/' . $name); $i++) {
        $name = 'care4all-' . date('Ymd-His', time() + $i) . '-' . $kind . '.sqlite';
    }
    $target = $dir . '/' . $name;
    try {
        if (backup_can_restore()) {
            $source = new SQLite3(DB_FILE, SQLITE3_OPEN_READONLY);
            $source->enableExceptions(true);
            $source->busyTimeout(10000);
            $destination = new SQLite3($target, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
            $destination->enableExceptions(true);
            $ok = $source->backup($destination);
            $destination->close();
            $source->close();
            if (! $ok) throw new RuntimeException('backup failed');
        } else {
            db()->prepare('VACUUM INTO ?')->execute([$target]);
        }
        @chmod($target, 0600);
        backup_check_file($target);
    } catch (Throwable $error) {
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) if (is_file($target . $suffix)) @unlink($target . $suffix);
        error_log('Care4All backup failed: ' . $error->getMessage());
        throw new RuntimeException('Não foi possível criar a cópia de segurança.');
    }
    backup_prune();
    return $name;
}

/** Throws unless the file is an intact Care4All database. */
function backup_check_file(string $path): void
{
    $handle = @fopen($path, 'rb');
    $header = $handle ? fread($handle, 16) : '';
    if ($handle) fclose($handle);
    if ($header !== "SQLite format 3\0") throw new InvalidArgumentException('O ficheiro não é uma cópia de segurança do Care4All.');
    try {
        $check = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $integrity = $check->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
        $tables = $check->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        $admins = in_array('users', $tables, true) ? (int) $check->query("SELECT COUNT(*) FROM users WHERE role = 'ADMIN'")->fetchColumn() : 0;
        $check = null;
    } catch (Throwable) {
        throw new InvalidArgumentException('O ficheiro está danificado ou não é uma cópia do Care4All.');
    }
    if ($integrity !== ['ok']) throw new InvalidArgumentException('O ficheiro está danificado (falhou a verificação de integridade).');
    if (array_diff(['users', 'carers', 'patients', 'services'], $tables)) throw new InvalidArgumentException('O ficheiro não é uma cópia de segurança do Care4All.');
    if ($admins < 1) throw new InvalidArgumentException('A cópia não tem nenhum utilizador de Administração; não seria possível entrar depois de restaurar.');
}

function backup_list(): array
{
    $items = [];
    foreach (glob(backup_dir() . '/care4all-*.sqlite') ?: [] as $path) {
        $name = basename($path);
        if (! backup_valid_name($name)) continue;
        preg_match('/^care4all-(\d{8})-(\d{6})-(.+)\.sqlite$/', $name, $m);
        $items[] = ['name' => $name, 'kind' => $m[3], 'size' => filesize($path) ?: 0,
            'created_at' => DateTimeImmutable::createFromFormat('Ymd His', $m[1] . ' ' . $m[2])->format('Y-m-d H:i:s')];
    }
    usort($items, fn ($a, $b) => strcmp($b['name'], $a['name']));
    return $items;
}

/** Keeps the latest automatic and pre-restore copies; manual copies stay until deleted. */
function backup_prune(): void
{
    $byKind = [];
    foreach (backup_list() as $item) $byKind[$item['kind']][] = $item['name'];
    foreach (['auto' => BACKUP_KEEP_AUTO, 'antes-restauro' => BACKUP_KEEP_BEFORE_RESTORE] as $kind => $keep) {
        foreach (array_slice($byKind[$kind] ?? [], $keep) as $name) @unlink(backup_dir() . '/' . $name);
    }
}

/** Daily automatic copy, taken on the first visit after 24 h. Never breaks the page. */
function backup_auto_if_due(): void
{
    try {
        $dir = backup_dir();
        foreach (backup_list() as $item) {
            if ($item['kind'] === 'auto') {
                if (strtotime($item['created_at']) > time() - 86400) return;
                break;
            }
        }
        $lock = fopen($dir . '/.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) return;
        try {
            clearstatcache();
            $latest = array_values(array_filter(backup_list(), fn ($i) => $i['kind'] === 'auto'))[0] ?? null;
            if (! $latest || strtotime($latest['created_at']) <= time() - 86400) backup_create('auto');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    } catch (Throwable $error) {
        error_log('Care4All automatic backup skipped: ' . $error->getMessage());
    }
}

/**
 * Replaces the live database with $path. A safety copy of the current data is taken
 * first, so a restore can itself be undone. Returns the safety copy's name.
 */
function backup_restore_file(string $path): string
{
    if (! backup_can_restore()) throw new RuntimeException('Este servidor não tem a extensão SQLite3 do PHP necessária para restaurar.');
    backup_check_file($path);
    $safety = backup_create('antes-restauro');
    $source = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $source->enableExceptions(true);
    $destination = new SQLite3(DB_FILE, SQLITE3_OPEN_READWRITE);
    $destination->enableExceptions(true);
    $destination->busyTimeout(15000);
    try {
        if (! $source->backup($destination)) throw new RuntimeException('restore failed');
        $integrity = $destination->querySingle('PRAGMA integrity_check');
        if ($integrity !== 'ok') throw new RuntimeException('integrity after restore: ' . $integrity);
    } catch (Throwable $error) {
        error_log('Care4All restore failed: ' . $error->getMessage());
        throw new RuntimeException('O restauro falhou. Os dados atuais estão na cópia ' . $safety . '.');
    } finally {
        $destination->close();
        $source->close();
    }
    return $safety;
}

function backup_download(string $name): never
{
    if (! backup_valid_name($name) || ! is_file(backup_dir() . '/' . $name)) {
        http_response_code(404);
        exit('Cópia não encontrada.');
    }
    $path = backup_dir() . '/' . $name;
    header('Content-Type: application/vnd.sqlite3');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

function backup_size_label(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', ' ') . ' MB' : number_format(max(1, $bytes / 1024), 0, ',', ' ') . ' KB';
}
