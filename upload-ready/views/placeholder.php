<?php
require_role(['ADMIN', 'EDITOR']);
$pdo = db();
$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$version = $pdo->query('SELECT version FROM schema_migrations ORDER BY applied_at DESC, version DESC LIMIT 1')->fetchColumn();
$isAdmin = current_user()['role'] === 'ADMIN';
$backups = $isAdmin ? backup_list() : [];
layout('Configurações - Care4All', function () use ($secure, $version, $isAdmin, $backups) { ?>
    <div class="page-head"><div><h1>Configurações</h1><p class="muted">Care4All V2</p></div></div>
    <section class="card list-panel settings-panel">
        <div class="list-panel-head"><h2>Aplicação</h2></div>
        <dl class="settings-list">
            <dt>Empresa</dt><dd><?= e(COMPANY_NAME) ?></dd>
            <dt>Idioma</dt><dd>Português de Portugal</dd>
            <dt>Fuso horário</dt><dd><?= e(APP_TIMEZONE) ?></dd>
            <dt>Ligação</dt><dd><?= $secure ? 'HTTPS' : 'HTTP' ?></dd>
            <dt>Versão do esquema</dt><dd><?= e((string) $version) ?></dd>
            <dt>Base de dados</dt><dd>SQLite</dd>
        </dl>
    </section>
    <?php if ($isAdmin): $lastAuto = array_values(array_filter($backups, fn ($b) => $b['kind'] === 'auto'))[0] ?? null; ?>
    <section class="card list-panel backups-panel" id="copias">
        <div class="list-panel-head"><div><h2>Cópias de segurança</h2><p class="muted">É feita uma cópia automática por dia (ficam as últimas <?= BACKUP_KEEP_AUTO ?>). Pode criar uma cópia sempre que quiser, por exemplo antes de uma alteração grande.<?php if ($lastAuto): ?> Última automática: <?= e(date('d/m/Y H:i', strtotime($lastAuto['created_at']))) ?>.<?php endif; ?></p></div>
            <form method="post"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="create_backup"><button class="btn btn-primary" type="submit"><i data-lucide="database-backup" aria-hidden="true"></i>Criar cópia agora</button></form></div>
        <p class="backup-note"><i data-lucide="info" aria-hidden="true"></i>As cópias ficam guardadas no próprio servidor. Descarregue uma cópia regularmente (por exemplo, uma vez por semana) e guarde-a noutro sítio seguro. Contém dados pessoais e de saúde dos clientes.</p>
        <?php if (!$backups): ?><div class="empty-state"><strong>Ainda não existem cópias.</strong></div><?php else: ?>
        <div class="table-wrap"><table><thead><tr><th>Data</th><th>Tipo</th><th>Tamanho</th><th><span class="sr-only">Ações</span></th></tr></thead><tbody>
        <?php foreach ($backups as $backup): ?><tr>
            <td><strong><?= e(date('d/m/Y H:i:s', strtotime($backup['created_at']))) ?></strong></td>
            <td><span class="badge"><?= e(BACKUP_KINDS[$backup['kind']]) ?></span></td>
            <td><?= e(backup_size_label($backup['size'])) ?></td>
            <td><div class="btn-row backup-actions">
                <a class="btn btn-sm btn-secondary" href="index.php?page=backup.download&amp;file=<?= e(rawurlencode($backup['name'])) ?>"><i data-lucide="download" aria-hidden="true"></i>Descarregar</a>
                <?php if (backup_can_restore()): ?><form method="post" class="inline-form" data-restore-form data-confirm="Restaurar a cópia de <?= e(date('d/m/Y H:i', strtotime($backup['created_at']))) ?>? Todos os dados atuais são substituídos por esta cópia (antes disso é guardada automaticamente uma cópia dos dados atuais)."><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="restore_backup"><input type="hidden" name="file" value="<?= e($backup['name']) ?>"><input type="hidden" name="confirm_word" value=""><button class="btn btn-sm btn-secondary" type="submit"><i data-lucide="history" aria-hidden="true"></i>Restaurar</button></form><?php endif; ?>
                <form method="post" class="inline-form" data-confirm="Apagar esta cópia de segurança? Não pode ser desfeito."><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="delete_backup"><input type="hidden" name="file" value="<?= e($backup['name']) ?>"><button class="btn btn-sm btn-secondary btn-inactivate" type="submit" aria-label="Apagar cópia de <?= e(date('d/m/Y H:i', strtotime($backup['created_at']))) ?>"><i data-lucide="trash-2" aria-hidden="true"></i>Apagar</button></form>
            </div></td>
        </tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
    </section>
    <section class="card list-panel backups-panel">
        <div class="list-panel-head"><div><h2>Restaurar a partir de um ficheiro</h2><p class="muted">Use uma cópia descarregada antes (ficheiro <code>.sqlite</code>). Todos os dados atuais são substituídos; antes disso é guardada automaticamente uma cópia dos dados atuais, para poder voltar atrás.</p></div></div>
        <?php if (backup_can_restore()): ?>
        <form method="post" enctype="multipart/form-data" class="form-grid backup-upload" data-confirm="Restaurar a partir deste ficheiro? Todos os dados atuais são substituídos."><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="restore_upload">
            <label class="field"><span class="label">Ficheiro da cópia</span><input class="input" type="file" name="backup_file" accept=".sqlite,application/vnd.sqlite3,application/octet-stream" required></label>
            <label class="field"><span class="label">Para confirmar, escreva RESTAURAR</span><input class="input" name="confirm_word" autocomplete="off" required pattern="RESTAURAR"></label>
            <div class="btn-row"><button class="btn btn-danger" type="submit"><i data-lucide="upload" aria-hidden="true"></i>Restaurar ficheiro</button></div>
        </form>
        <?php else: ?><div class="alert alert-error">Este servidor não tem a extensão SQLite3 do PHP, necessária para restaurar. As cópias continuam a ser criadas e podem ser descarregadas.</div><?php endif; ?>
    </section>
    <script src="assets/backups.js?v=20261126" defer></script>
    <?php endif; ?>
<?php });


