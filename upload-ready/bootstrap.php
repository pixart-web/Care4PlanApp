<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/security.php';

ini_set('display_errors', '0');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params(['httponly' => true, 'secure' => request_is_https(), 'samesite' => 'Lax', 'path' => '/']);
session_start();
require_once __DIR__ . '/lib/scheduling.php';
require_once __DIR__ . '/lib/profiles.php';
require_once __DIR__ . '/lib/rates.php';
require_once __DIR__ . '/lib/planning.php';
require_once __DIR__ . '/lib/reports.php';
set_exception_handler('application_exception');
enforce_authenticated_session_lifetime();
if (PHP_SAPI !== 'cli') {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self' https://api.ipma.pt; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cache-Control: no-store');
    header('Pragma: no-cache');
    if (request_is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (! is_dir(__DIR__ . '/data')) {
        mkdir(__DIR__ . '/data', 0755, true);
    }

    $pdo = new PDO('sqlite:' . DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    migrate($pdo);
    seed($pdo);

    return $pdo;
}

function migrate(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            username TEXT NOT NULL UNIQUE,
            password TEXT NOT NULL,
            role TEXT NOT NULL CHECK(role IN ('ADMIN', 'EDITOR', 'CARER')),
            carer_id INTEGER NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS carers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NULL,
            name TEXT NOT NULL,
            age INTEGER NULL,
            phone TEXT NOT NULL,
            email TEXT NULL,
            color_hex TEXT NOT NULL UNIQUE,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS patients (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            age INTEGER NULL,
            address TEXT NOT NULL,
            observations TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );


        CREATE TABLE IF NOT EXISTS reports (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            body TEXT NOT NULL,
            sender_user_id INTEGER NOT NULL,
            sender_role TEXT NOT NULL CHECK(sender_role IN ('ADMIN', 'EDITOR', 'CARER')),
            carer_id INTEGER NULL,
            patient_id INTEGER NULL,
            read_by_admin_at TEXT NULL,
            read_by_carer_at TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            FOREIGN KEY(sender_user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY(carer_id) REFERENCES carers(id) ON DELETE SET NULL,
            FOREIGN KEY(patient_id) REFERENCES patients(id) ON DELETE SET NULL
        );
        CREATE TABLE IF NOT EXISTS report_replies (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            report_id INTEGER NOT NULL,
            sender_user_id INTEGER NOT NULL,
            sender_role TEXT NOT NULL CHECK(sender_role IN ('ADMIN', 'EDITOR', 'CARER')),
            body TEXT NOT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY(report_id) REFERENCES reports(id) ON DELETE CASCADE,
            FOREIGN KEY(sender_user_id) REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE TABLE IF NOT EXISTS entity_movements (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entity_type TEXT NOT NULL CHECK(entity_type IN ('PATIENT', 'CARER')),
            entity_name TEXT NOT NULL,
            direction TEXT NOT NULL CHECK(direction IN ('IN', 'OUT')),
            created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS services (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            patient_id INTEGER NOT NULL,
            carer_id INTEGER NOT NULL,
            starts_at TEXT NOT NULL,
            ends_at TEXT NOT NULL,
            hourly_rate REAL NOT NULL,
            status TEXT NOT NULL DEFAULT 'SCHEDULED' CHECK(status IN ('SCHEDULED', 'DONE', 'CANCELLED')),
            done_at TEXT NULL,
            done_by_user_id INTEGER NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            UNIQUE(carer_id, starts_at),
            FOREIGN KEY(patient_id) REFERENCES patients(id) ON DELETE CASCADE,
            FOREIGN KEY(carer_id) REFERENCES carers(id) ON DELETE CASCADE,
            FOREIGN KEY(done_by_user_id) REFERENCES users(id) ON DELETE SET NULL
        );
    ");

    ensure_column($pdo, 'patients', 'observations', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'birth_date', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'tax_number', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'sns_number', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'postal_code', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'city', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'phone', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'email', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'emergency_contact_name', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'emergency_contact_relationship', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'emergency_contact_phone', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'emergency_contact_email', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'doctor_name', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'health_unit', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'diagnoses', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'allergies', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'medication', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'medication_schedule', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'mobility', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'cognition', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'fall_risk', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'incontinence', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'food_restrictions', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'care_needs', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'daily_routine', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'preferences', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'avoid', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'special_instructions', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'home_access', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'pets', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'equipment', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'status', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'support_start_date', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'contracted_hours', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'client_hourly_rate', 'REAL NULL');
    ensure_column($pdo, 'patients', 'service_type', 'TEXT NULL');
    ensure_column($pdo, 'patients', 'admin_notes', 'TEXT NULL');
    ensure_column($pdo, 'carers', 'pocket_adjustment', 'REAL NOT NULL DEFAULT 0');
    ensure_column($pdo, 'services', 'observations', 'TEXT NULL');
    ensure_column($pdo, 'services', 'municipality', 'TEXT NULL');
    ensure_column($pdo, 'report_replies', 'read_by_carer_at', 'TEXT NULL');
    migrate_v2($pdo);
    scheduling_migrate($pdo);
    profiles_migrate($pdo);
}


function sync_carer_usernames(PDO $pdo): void
{
    $stmt = $pdo->query('SELECT users.id AS user_id, carers.name AS carer_name FROM users JOIN carers ON carers.id = users.carer_id');
    $update = $pdo->prepare('UPDATE users SET name = ?, username = ?, updated_at = ? WHERE id = ?');
    $conflict = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ? AND id != ?');

    foreach ($stmt->fetchAll() as $row) {
        $name = trim((string) $row['carer_name']);
        if ($name === '') {
            continue;
        }
        $conflict->execute([$name, (int) $row['user_id']]);
        if ((int) $conflict->fetchColumn() === 0) {
            $update->execute([$name, $name, now(), (int) $row['user_id']]);
        }
    }
}
function record_entity_movement(PDO $pdo, string $entityType, string $entityName, string $direction): void
{
    $stmt = $pdo->prepare('INSERT INTO entity_movements (entity_type, entity_name, direction, created_at) VALUES (?, ?, ?, ?)');
    $stmt->execute([$entityType, $entityName, $direction, now()]);
}
function ensure_column(PDO $pdo, string $table, string $column, string $definition): void
{
    $columns = $pdo->query("PRAGMA table_info({$table})")->fetchAll();
    foreach ($columns as $existing) {
        if ($existing['name'] === $column) {
            return;
        }
    }

    $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
}

function seed(PDO $pdo): void
{
    // Existing installations need no write lock. Recheck under the lock on first install.
    if ($pdo->query('SELECT 1 FROM users LIMIT 1')->fetchColumn()) return;
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        if ((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
            if (!valid_new_password(INITIAL_ADMIN_PASSWORD)) {
                throw new RuntimeException('Initial setup requires a configured password.');
            }
            $insert = $pdo->prepare('INSERT INTO users (name, username, password, role, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
            foreach (INITIAL_ADMINS as $admin) {
                $insert->execute([$admin, $admin, password_hash(INITIAL_ADMIN_PASSWORD, PASSWORD_DEFAULT), 'ADMIN', now(), now()]);
            }
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $error) {
        $pdo->exec('ROLLBACK');
        throw $error;
    }
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['_csrf'];
}

function verify_csrf(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (empty($_SESSION['_csrf']) || !is_string($_POST['_csrf'] ?? null) || !hash_equals($_SESSION['_csrf'], $_POST['_csrf']))) {
        http_response_code(419);
        exit('Sessao expirada. Volte atras e tente novamente.');
    }
}

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    // An inactivated carer loses access straight away.
    $stmt = db()->prepare("SELECT users.* FROM users LEFT JOIN carers ON carers.id = users.carer_id WHERE users.id = ? AND (users.role != 'CARER' OR TRIM(COALESCE(carers.inactive_since, '')) = '')");
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch() ?: null;
}

function require_auth(): array
{
    $user = current_user();
    if (! $user) {
        redirect('login');
    }

    return $user;
}

function require_role(array $roles): array
{
    $user = require_auth();
    if (! in_array($user['role'], $roles, true)) {
        http_response_code(403);
        exit('Acesso negado.');
    }

    return $user;
}

function redirect(string $page): never
{
    header('Location: index.php?page=' . urlencode($page));
    exit;
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function money(float|int|string $value): string
{
    return number_format((float) $value, 2, ',', ' ') . ' EUR';
}

function date_input(string $value): string
{
    return str_replace(' ', 'T', substr($value, 0, 16));
}

function generate_unique_color(): string
{
    $count = (int) db()->query('SELECT COUNT(*) FROM carers')->fetchColumn();
    $goldenAngle = 137.508;

    for ($attempt = 0; $attempt < 720; $attempt++) {
        $hue = fmod(($count + $attempt) * $goldenAngle, 360);
        $color = hsl_to_hex($hue, 68, 46);
        $stmt = db()->prepare('SELECT COUNT(*) FROM carers WHERE color_hex = ?');
        $stmt->execute([$color]);
        if ((int) $stmt->fetchColumn() === 0) {
            return $color;
        }
    }

    throw new RuntimeException('Nao foi possivel gerar uma cor unica.');
}

function hsl_to_hex(float $h, float $s, float $l): string
{
    $s /= 100;
    $l /= 100;
    $c = (1 - abs(2 * $l - 1)) * $s;
    $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
    $m = $l - $c / 2;

    if ($h < 60) {
        [$r, $g, $b] = [$c, $x, 0];
    } elseif ($h < 120) {
        [$r, $g, $b] = [$x, $c, 0];
    } elseif ($h < 180) {
        [$r, $g, $b] = [0, $c, $x];
    } elseif ($h < 240) {
        [$r, $g, $b] = [0, $x, $c];
    } elseif ($h < 300) {
        [$r, $g, $b] = [$x, 0, $c];
    } else {
        [$r, $g, $b] = [$c, 0, $x];
    }

    return sprintf('#%02x%02x%02x', (int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255));
}

/** A client is active unless the profile says Inativo, Suspenso or Terminado (empty counts as Ativo). */
function patient_is_active(?string $status): bool
{
    return ! in_array(trim((string) $status), ['Inativo', 'Suspenso', 'Terminado'], true);
}

/** A carer is active until "Inativar" stamps inactive_since. */
function carer_is_active(array $carer): bool
{
    return trim((string) ($carer['inactive_since'] ?? '')) === '';
}

/**
 * Inactivate or reactivate a client or carer. Inactivating cancels the future scheduled
 * services (past and done services stay as history). Returns the number cancelled.
 */
function set_entity_active(PDO $pdo, string $kind, int $id, bool $active): int
{
    $now = now();
    if ($kind === 'patient') {
        $pdo->prepare('UPDATE patients SET status = ?, updated_at = ? WHERE id = ?')->execute([$active ? 'Ativo' : 'Inativo', $now, $id]);
        $column = 'patient_id';
    } else {
        $pdo->prepare('UPDATE carers SET inactive_since = ?, updated_at = ? WHERE id = ?')->execute([$active ? null : $now, $now, $id]);
        $column = 'carer_id';
    }
    if ($active) return 0;
    $cancel = $pdo->prepare("UPDATE services SET status = 'CANCELLED', updated_at = ? WHERE {$column} = ? AND status = 'SCHEDULED' AND starts_at >= ?");
    $cancel->execute([$now, $id, $now]);
    return $cancel->rowCount();
}

/** Small "Inativar" / "Reativar" button for a client or carer row. */
function active_toggle_form(string $kind, int $id, string $name, bool $isActive): void
{
    $who = $kind === 'carer' ? 'a cuidadora' : 'o cliente';
    $confirm = $isActive
        ? 'Inativar ' . $who . ' ' . $name . '? Deixa de aparecer nas escalas e no calendário e as marcações futuras agendadas são canceladas.'
        : 'Reativar ' . $who . ' ' . $name . '? Volta a aparecer nas escalas.'; ?>
    <form method="post" class="inline-form" data-confirm="<?= e($confirm) ?>"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="set_active"><input type="hidden" name="kind" value="<?= $kind ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="active" value="<?= $isActive ? '0' : '1' ?>"><button class="btn btn-sm <?= $isActive ? 'btn-secondary btn-inactivate' : 'btn-primary' ?>" type="submit"><i data-lucide="<?= $isActive ? 'user-x' : 'user-check' ?>" aria-hidden="true"></i><?= $isActive ? 'Inativar' : 'Reativar' ?></button></form>
<?php }

/** Portuguese label for a stored role code (the code itself stays unchanged in the database). */
function role_label(string $role): string
{
    return ['ADMIN' => 'Administração', 'EDITOR' => 'Coordenação', 'CARER' => 'Cuidadora'][$role] ?? $role;
}

function carer_status(int $carerId): string
{
    $stmt = db()->prepare("SELECT COUNT(*) FROM services WHERE carer_id = ? AND status != 'CANCELLED' AND starts_at <= ? AND ends_at > ?");
    $stmt->execute([$carerId, now(), now()]);
    return (int) $stmt->fetchColumn() > 0 ? 'Em serviço' : 'Livre';
}

function pocket_for_carer(int $carerId): float
{
    $start = date('Y-m-01 00:00:00');
    $end = date('Y-m-t 23:59:59');
    $availableAt = date('Y-m-d H:i:s', strtotime('-15 minutes'));
    $stmt = db()->prepare("SELECT * FROM services WHERE carer_id = ? AND status != 'CANCELLED' AND starts_at BETWEEN ? AND ? AND ends_at <= ?");
    $stmt->execute([$carerId, $start, $end, $availableAt]);
    $servicesTotal = array_sum(array_map(fn($service)=>service_rate_amount($service),$stmt->fetchAll()));

    $adjustment = db()->prepare('SELECT COALESCE(pocket_adjustment, 0) FROM carers WHERE id = ?');
    $adjustment->execute([$carerId]);

    return $servicesTotal + (float) $adjustment->fetchColumn();
}

/**
 * Carer dashboard Pocket for the current month:
 * - receivable: services already finished (as pocket_for_carer) plus adjustments;
 * - estimate: every non-cancelled service of the month plus adjustments.
 */
function carer_pocket_summary(PDO $pdo, int $carerId): array
{
    $start = date('Y-m-01 00:00:00');
    $end = date('Y-m-t 23:59:59');
    $stmt = $pdo->prepare("SELECT * FROM services WHERE carer_id = ? AND status != 'CANCELLED' AND starts_at BETWEEN ? AND ?");
    $stmt->execute([$carerId, $start, $end]);
    $estimate = array_sum(array_map(fn($service) => service_rate_amount($service), $stmt->fetchAll()));

    $adjustments = 0.0;
    $hasTable = (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'carer_adjustments'")->fetchColumn();
    if ($hasTable) {
        $sum = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM carer_adjustments WHERE carer_id = ? AND incurred_on BETWEEN ? AND ?');
        $sum->execute([$carerId, substr($start, 0, 10), substr($end, 0, 10)]);
        $adjustments = (float) $sum->fetchColumn();
    }
    $manual = $pdo->prepare('SELECT COALESCE(pocket_adjustment, 0) FROM carers WHERE id = ?');
    $manual->execute([$carerId]);
    $manualAdjustment = (float) $manual->fetchColumn();

    return [
        // pocket_for_carer already includes the manual adjustment.
        'receivable' => round(pocket_for_carer($carerId) + $adjustments, 2),
        'estimate' => round($estimate + $manualAdjustment + $adjustments, 2),
    ];
}

function service_pocket_value(array $service): float
{
    return round(service_rate_amount($service), 2);
}

function has_overlap(int $carerId, string $start, string $end, ?int $ignoreId = null): bool
{
    $sql = "SELECT COUNT(*) FROM services WHERE carer_id = ? AND status != 'CANCELLED' AND starts_at < ? AND ends_at > ?";
    $params = [$carerId, $end, $start];
    if ($ignoreId) {
        $sql .= ' AND id != ?';
        $params[] = $ignoreId;
    }

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn() > 0;
}

function layout(string $title, callable $content): void
{
    $user = current_user();
    require __DIR__ . '/views/layout.php';
}
