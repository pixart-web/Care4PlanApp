<?php
declare(strict_types=1);
require_once $root . '/upload-ready/lib/backups.php';

test('In-app backups: create, list, validate, restore with a safety copy, and prune', function () use ($pdo): void {
    $dir = backup_dir();
    try {
        check(is_file($dir . '/.htaccess'));
        $name = backup_create('manual');
        check(backup_valid_name($name));
        same($name, backup_list()[0]['name']);
        $marker = 'Backup marker ' . bin2hex(random_bytes(4));
        $pdo->prepare('UPDATE patients SET observations = ? WHERE id = (SELECT MIN(id) FROM patients)')->execute([$marker]);
        $safety = backup_restore_file($dir . '/' . $name);
        check(str_ends_with($safety, '-antes-restauro.sqlite'));
        $after = $pdo->query('SELECT observations FROM patients WHERE id = (SELECT MIN(id) FROM patients)')->fetchColumn();
        check($after !== $marker, 'restore did not replace data');
        // The safety copy holds the data from before the restore.
        $safe = new PDO('sqlite:' . $dir . '/' . $safety);
        same($marker, $safe->query('SELECT observations FROM patients WHERE id = (SELECT MIN(id) FROM patients)')->fetchColumn());
        $safe = null;
        // Junk and path tricks are refused.
        check(!backup_valid_name('../care4all.sqlite')); check(!backup_valid_name('care4all-20260101-000000-manual.sqlite/../x'));
        file_put_contents($dir . '/junk.bin', 'not a database');
        rejects(fn () => backup_check_file($dir . '/junk.bin'));
        // Automatic copies: one per day, older ones pruned beyond the limit.
        backup_auto_if_due(); backup_auto_if_due();
        same(1, count(array_filter(backup_list(), fn ($b) => $b['kind'] === 'auto')));
        for ($i = 0; $i < BACKUP_KEEP_AUTO + 3; $i++) copy($dir . '/' . $name, $dir . '/care4all-2001' . sprintf('%04d', 101 + $i) . '-000000-auto.sqlite');
        backup_prune();
        same(BACKUP_KEEP_AUTO, count(array_filter(backup_list(), fn ($b) => $b['kind'] === 'auto')));
    } finally {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) if (is_file($file)) @unlink($file);
        @rmdir($dir);
    }
});
