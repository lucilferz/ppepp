<?php
/**
 * ============================================================================
 * HIDDEN STANDALONE DATABASE MIGRATION & SCHEMA SYNC TOOL
 * Platform PPEPP Fakultas
 * ============================================================================
 * Cara Pakai:
 * 1. Buka langsung di browser (tidak ada link di menu UI):
 *    - Lokal  : http://ppepp.test:8080/public/_sys_db_migrate.php
 *    - Hosting: https://domain-anda.com/_sys_db_migrate.php (atau /public/_sys_db_migrate.php)
 * 2. Login sebagai Kaprodi/Dekan di aplikasi, ATAU masukkan MIGRATE_SECRET_KEY di bawah.
 * 3. Tool ini HANYA melakukan operasi non-destruktif (CREATE TABLE IF NOT EXISTS,
 *    ADD COLUMN, ADD INDEX, MODIFY COLUMN opsional) — TIDAK PERNAH DROP TABLE,
 *    DROP COLUMN, TRUNCATE, atau DELETE data yang sudah ada.
 * ============================================================================
 */

declare(strict_types=1);

// Ubah kunci akses rahasia ini sebelum/sesudah upload ke hosting jika diperlukan
define('MIGRATE_SECRET_KEY', 'ppepp-migrate-2026');

$rootPath = dirname(__DIR__);
require_once $rootPath . '/config/app.php';
require_once $rootPath . '/config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_name(SESSION_NAME);
    session_start();
}

// ============================================================================
// 1. OTENTIKASI TERSEMBUNYI (Role Kaprodi/Dekan ATAU Secret Key)
// ============================================================================
$authError = '';
if (isset($_GET['logout_migrate'])) {
    unset($_SESSION['_migrate_unlocked']);
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'unlock') {
    $inputKey = trim((string)($_POST['secret_key'] ?? ''));
    if (hash_equals(MIGRATE_SECRET_KEY, $inputKey)) {
        $_SESSION['_migrate_unlocked'] = true;
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    }
    $authError = 'Kunci akses migrasi salah.';
}

$sessionRole = $_SESSION['user']['role'] ?? '';
$isAuthorized = in_array($sessionRole, ['kaprodi', 'dekan'], true) || !empty($_SESSION['_migrate_unlocked']);

if (!$isAuthorized) {
    renderLockScreen($authError);
    exit;
}

// ============================================================================
// 2. KONEKSI DATABASE HOSTING / LOKAL
// ============================================================================
try {
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo '<div style="font-family:sans-serif;max-width:640px;margin:40px auto;padding:20px;border:1px solid #fecaca;background:#fef2f2;color:#991b1b;border-radius:8px;">';
    echo '<h3>Koneksi Database Gagal</h3><p>' . htmlspecialchars($e->getMessage()) . '</p>';
    echo '<p style="font-size:13px;color:#7f1d1d;">Periksa konfigurasi di <code>config/database.php</code>.</p></div>';
    exit;
}

// Pastikan tabel riwayat migrasi ada (non-destruktif)
ensureMigrationHistoryTable($pdo);

// ============================================================================
// 3. EXPORT SKEMA LOKAL (STRUCTURE ONLY)
// ============================================================================
if (isset($_GET['export_schema']) && $_GET['export_schema'] === '1') {
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $filename = 'schema_' . DB_NAME . '_' . date('Y-m-d_His') . '.sql';
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "-- Schema Snapshot (Structure Only): " . DB_NAME . "\n";
    echo "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
    echo "SET FOREIGN_KEY_CHECKS=0;\n\n";
    foreach ($tables as $t) {
        if ($t === '_db_migrations') continue;
        $row = $pdo->query("SHOW CREATE TABLE `{$t}`")->fetch();
        if (!empty($row['Create Table'])) {
            echo $row['Create Table'] . ";\n\n";
        }
    }
    echo "SET FOREIGN_KEY_CHECKS=1;\n";
    exit;
}

// ============================================================================
// 4. PARSING & DIFF ENGINE
// ============================================================================
$defaultSqlPath = $rootPath . '/database/ppepp.sql';
$schemaSource   = 'default';
$schemaSql      = '';
$notices        = [];
$errors         = [];
$execLogs       = [];

// Simpan sumber SQL di session jika user upload/paste agar tetap bisa di-apply setelah preview
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'load_schema') {
        $mode = $_POST['source_mode'] ?? 'default';
        if ($mode === 'upload' && !empty($_FILES['sql_file']['tmp_name'])) {
            $content = file_get_contents($_FILES['sql_file']['tmp_name']);
            if ($content !== false && trim($content) !== '') {
                $_SESSION['_migrate_custom_sql'] = $content;
                $_SESSION['_migrate_source_label'] = 'Upload: ' . basename($_FILES['sql_file']['name']);
                $notices[] = 'File SQL berhasil dimuat untuk perbandingan skema.';
            } else {
                $errors[] = 'File SQL kosong atau gagal dibaca.';
            }
        } elseif ($mode === 'paste') {
            $pasted = trim((string)($_POST['pasted_sql'] ?? ''));
            if ($pasted !== '') {
                $_SESSION['_migrate_custom_sql'] = $pasted;
                $_SESSION['_migrate_source_label'] = 'SQL Manual (Paste)';
                $notices[] = 'SQL skema berhasil dimuat untuk perbandingan.';
            } else {
                $errors[] = 'Kolom SQL tidak boleh kosong.';
            }
        } else {
            unset($_SESSION['_migrate_custom_sql'], $_SESSION['_migrate_source_label']);
            $notices[] = 'Menggunakan skema bawaan dari database/ppepp.sql.';
        }
    } elseif ($action === 'apply_sync') {
        $selectedOps = $_POST['ops'] ?? [];
        $revisionTag = trim((string)($_POST['revision_note'] ?? 'Sync Skema Non-Destruktif'));

        $activeSql = $_SESSION['_migrate_custom_sql'] ?? (file_exists($defaultSqlPath) ? file_get_contents($defaultSqlPath) : '');
        $targetSchema = parseSqlSchema($activeSql);
        $currentSchema = inspectCurrentDatabase($pdo);
        $plan = buildNonDestructiveDiff($targetSchema, $currentSchema);

        $allOpsById = [];
        foreach ($plan['operations'] as $op) {
            $allOpsById[$op['id']] = $op;
        }

        $executed = 0;
        $failed   = 0;
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($selectedOps as $opId) {
            if (!isset($allOpsById[$opId])) continue;
            $op = $allOpsById[$opId];
            try {
                $pdo->exec($op['sql']);
                $execLogs[] = ['ok' => true, 'label' => $op['label'], 'sql' => $op['sql']];
                $executed++;
            } catch (Throwable $e) {
                $execLogs[] = ['ok' => false, 'label' => $op['label'], 'sql' => $op['sql'], 'error' => $e->getMessage()];
                $failed++;
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        if ($executed > 0 || $failed > 0) {
            recordMigration($pdo, $revisionTag . " ({$executed} berhasil, {$failed} gagal)", implode("\n", array_column($execLogs, 'sql')), $failed === 0 ? 'success' : 'partial');
        }
        if ($executed > 0 && $failed === 0) {
            $notices[] = "Migrasi selesai: {$executed} perubahan skema berhasil diterapkan tanpa menghapus data.";
        } elseif ($failed > 0) {
            $errors[] = "Migrasi selesai dengan catatan: {$executed} berhasil, {$failed} gagal. Lihat log di bawah.";
        } else {
            $notices[] = 'Tidak ada operasi yang dipilih untuk dijalankan.';
        }
    } elseif ($action === 'run_revision_sql') {
        $revName = trim((string)($_POST['rev_name'] ?? 'Revisi Manual ' . date('Y-m-d H:i')));
        $revSql  = trim((string)($_POST['rev_sql'] ?? ''));

        if ($revSql === '') {
            $errors[] = 'Query SQL revisi tidak boleh kosong.';
        } elseif ($danger = detectDestructiveSql($revSql)) {
            $errors[] = "DIBLOKIR demi keamanan data: Terdeteksi perintah destruktif ({$danger}). Tool ini hanya mengizinkan perubahan non-destruktif.";
        } else {
            $statements = splitSqlStatements($revSql);
            $okCount = 0;
            $errCount = 0;
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($statements as $stmtSql) {
                if (trim($stmtSql) === '') continue;
                try {
                    $pdo->exec($stmtSql);
                    $execLogs[] = ['ok' => true, 'label' => 'Revisi SQL', 'sql' => $stmtSql];
                    $okCount++;
                } catch (Throwable $e) {
                    $execLogs[] = ['ok' => false, 'label' => 'Revisi SQL', 'sql' => $stmtSql, 'error' => $e->getMessage()];
                    $errCount++;
                }
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            recordMigration($pdo, $revName, $revSql, $errCount === 0 ? 'success' : 'failed');
            if ($errCount === 0) {
                $notices[] = "Revisi \"{$revName}\" berhasil dijalankan ({$okCount} statement).";
            } else {
                $errors[] = "Revisi \"{$revName}\": {$okCount} berhasil, {$errCount} gagal.";
            }
        }
    }
}

$sourceLabel = $_SESSION['_migrate_source_label'] ?? 'database/ppepp.sql (Default)';
$activeSql   = $_SESSION['_migrate_custom_sql'] ?? (file_exists($defaultSqlPath) ? file_get_contents($defaultSqlPath) : '');

$targetSchema  = parseSqlSchema($activeSql);
$currentSchema = inspectCurrentDatabase($pdo);
$diffPlan      = buildNonDestructiveDiff($targetSchema, $currentSchema);
$history       = $pdo->query('SELECT * FROM `_db_migrations` ORDER BY id DESC LIMIT 30')->fetchAll();

// ============================================================================
// FUNGSI HELPER PARSER & MIGRASI
// ============================================================================

function ensureMigrationHistoryTable(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `_db_migrations` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `description` VARCHAR(255) NOT NULL,
            `sql_executed` LONGTEXT NULL,
            `status` VARCHAR(30) NOT NULL DEFAULT 'success',
            `executed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function recordMigration(PDO $pdo, string $desc, string $sql, string $status): void
{
    $stmt = $pdo->prepare("INSERT INTO `_db_migrations` (`description`, `sql_executed`, `status`) VALUES (?, ?, ?)");
    $stmt->execute([mb_substr($desc, 0, 250), $sql, $status]);
}

function parseSqlSchema(string $sql): array
{
    $tables = [];
    if (trim($sql) === '') {
        return $tables;
    }
    $normalized = str_replace("\r\n", "\n", $sql);
    preg_match_all('/CREATE TABLE(?:\s+IF NOT EXISTS)?\s+`?([a-zA-Z0-9_]+)`?\s*\((.*?)\n\)\s*([^;]*);/is', $normalized, $matches, PREG_SET_ORDER);

    foreach ($matches as $m) {
        $tableName = $m[1];
        if ($tableName === '_db_migrations') continue;
        $body      = $m[2];
        $tableOpts = trim($m[3]);

        // Pastikan CREATE TABLE aman (IF NOT EXISTS) & hapus AUTO_INCREMENT agar bersih
        $cleanCreate = "CREATE TABLE IF NOT EXISTS `{$tableName}` (\n{$body}\n) " . preg_replace('/AUTO_INCREMENT=\d+\s*/i', '', $tableOpts);

        $columns = [];
        $indexes = [];
        $prevCol = null;

        foreach (explode("\n", $body) as $rawLine) {
            $line = trim($rawLine);
            $line = rtrim($line, ',');
            if ($line === '' || str_starts_with($line, '--')) continue;

            if (preg_match('/^`([a-zA-Z0-9_]+)`\s+(.+)$/i', $line, $cm)) {
                $colName = $cm[1];
                $colDef  = trim($cm[2]);
                $columns[$colName] = [
                    'name'       => $colName,
                    'definition' => $colDef,
                    'after'      => $prevCol,
                    'type_norm'  => normalizeColumnSignature($colDef),
                ];
                $prevCol = $colName;
            } elseif (preg_match('/^(UNIQUE\s+KEY|KEY|INDEX|FULLTEXT\s+KEY)\s+`?([a-zA-Z0-9_]+)`?\s*(\(.+\))$/i', $line, $im)) {
                $keyType = strtoupper(preg_replace('/\s+/', ' ', $im[1]));
                $keyName = $im[2];
                $keyCols = trim($im[3]);
                $indexes[$keyName] = [
                    'type' => $keyType,
                    'name' => $keyName,
                    'cols' => $keyCols,
                ];
            }
        }

        $tables[$tableName] = [
            'name'       => $tableName,
            'create_sql' => $cleanCreate,
            'columns'    => $columns,
            'indexes'    => $indexes,
        ];
    }

    return $tables;
}

function normalizeColumnSignature(string $def): string
{
    $d = strtolower($def);
    $d = preg_replace('/character set\s+[a-z0-9_]+/i', '', $d);
    $d = preg_replace('/collate\s+[a-z0-9_]+/i', '', $d);
    $d = preg_replace("/comment\s+'(?:[^'\\\\]|\\\\.)*'/i", '', $d);
    $d = preg_replace('/\s+/', ' ', trim($d));
    // Normalisasi int(11) vs int
    $d = preg_replace('/\bint\(\d+\)/', 'int', $d);
    $d = preg_replace('/\btinyint\(1\)/', 'tinyint(1)', $d);
    return trim($d);
}

function inspectCurrentDatabase(PDO $pdo): array
{
    $current = [];
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $t) {
        if ($t === '_db_migrations') continue;

        $cols = [];
        foreach ($pdo->query("SHOW FULL COLUMNS FROM `{$t}`")->fetchAll() as $c) {
            $sig = strtolower($c['Type']);
            if ($c['Null'] === 'NO') {
                $sig .= ' not null';
            } else {
                $sig .= ' null';
            }
            if ($c['Default'] !== null) {
                $defVal = strtoupper((string)$c['Default']) === 'CURRENT_TIMESTAMP'
                    ? 'current_timestamp'
                    : "'" . strtolower((string)$c['Default']) . "'";
                $sig .= ' default ' . $defVal;
            } elseif ($c['Null'] === 'YES') {
                $sig .= ' default null';
            }
            if (!empty($c['Extra'])) {
                $sig .= ' ' . strtolower($c['Extra']);
            }
            $sig = preg_replace('/\bint\(\d+\)/', 'int', $sig);
            $sig = preg_replace('/\s+/', ' ', trim($sig));

            $cols[$c['Field']] = [
                'name'      => $c['Field'],
                'type'      => $c['Type'],
                'null'      => $c['Null'],
                'default'   => $c['Default'],
                'extra'     => $c['Extra'],
                'type_norm' => $sig,
            ];
        }

        $idxs = [];
        foreach ($pdo->query("SHOW INDEX FROM `{$t}`")->fetchAll() as $idx) {
            $idxs[$idx['Key_name']] = true;
        }

        $current[$t] = [
            'name'    => $t,
            'columns' => $cols,
            'indexes' => $idxs,
        ];
    }

    return $current;
}

function buildNonDestructiveDiff(array $targetSchema, array $currentSchema): array
{
    $operations = [];
    $syncedTables = [];
    $extraLocalTables = [];

    foreach ($targetSchema as $tableName => $tDef) {
        if (!isset($currentSchema[$tableName])) {
            $operations[] = [
                'id'        => 'create_' . $tableName,
                'category'  => 'create_table',
                'table'     => $tableName,
                'label'     => "Buat tabel baru `{$tableName}`",
                'sql'       => $tDef['create_sql'] . ';',
                'checked'   => true,
                'risk'      => 'safe',
            ];
            continue;
        }

        $curCols = $currentSchema[$tableName]['columns'];
        $curIdxs = $currentSchema[$tableName]['indexes'];
        $tableHasDiff = false;

        foreach ($tDef['columns'] as $colName => $colDef) {
            if (!isset($curCols[$colName])) {
                $afterClause = ($colDef['after'] && (isset($curCols[$colDef['after']]) || isset($tDef['columns'][$colDef['after']])))
                    ? " AFTER `{$colDef['after']}`"
                    : '';
                $operations[] = [
                    'id'        => "addcol_{$tableName}_{$colName}",
                    'category'  => 'add_column',
                    'table'     => $tableName,
                    'label'     => "Tambah kolom `{$tableName}`.`{$colName}`",
                    'sql'       => "ALTER TABLE `{$tableName}` ADD COLUMN `{$colName}` {$colDef['definition']}{$afterClause};",
                    'checked'   => true,
                    'risk'      => 'safe',
                ];
                $tableHasDiff = true;
            } else {
                // Cek perbedaan definisi dasar (misal enum atau panjang varchar)
                $targetType = extractBaseType($colDef['definition']);
                $currentType = strtolower($curCols[$colName]['type']);
                $currentTypeNorm = preg_replace('/\bint\(\d+\)/', 'int', $currentType);
                $targetTypeNorm  = preg_replace('/\bint\(\d+\)/', 'int', $targetType);

                if ($targetTypeNorm !== '' && $targetTypeNorm !== $currentTypeNorm) {
                    $operations[] = [
                        'id'        => "modcol_{$tableName}_{$colName}",
                        'category'  => 'modify_column',
                        'table'     => $tableName,
                        'label'     => "Ubah tipe kolom `{$tableName}`.`{$colName}` ({$currentType} -> {$targetType})",
                        'sql'       => "ALTER TABLE `{$tableName}` MODIFY COLUMN `{$colName}` {$colDef['definition']};",
                        'checked'   => false, // Opsional, user centang manual jika memang ingin ubah tipe
                        'risk'      => 'review',
                    ];
                    $tableHasDiff = true;
                }
            }
        }

        foreach ($tDef['indexes'] as $idxName => $idxDef) {
            if (!isset($curIdxs[$idxName])) {
                $addClause = str_contains($idxDef['type'], 'UNIQUE') ? "ADD UNIQUE KEY `{$idxName}`" : "ADD INDEX `{$idxName}`";
                $operations[] = [
                    'id'        => "addidx_{$tableName}_{$idxName}",
                    'category'  => 'add_index',
                    'table'     => $tableName,
                    'label'     => "Tambah index `{$idxName}` pada `{$tableName}`",
                    'sql'       => "ALTER TABLE `{$tableName}` {$addClause} {$idxDef['cols']};",
                    'checked'   => true,
                    'risk'      => 'safe',
                ];
                $tableHasDiff = true;
            }
        }

        if (!$tableHasDiff) {
            $syncedTables[] = $tableName;
        }
    }

    foreach ($currentSchema as $curTable => $_) {
        if (!isset($targetSchema[$curTable])) {
            $extraLocalTables[] = $curTable;
        }
    }

    return [
        'operations'   => $operations,
        'synced'       => $syncedTables,
        'extra_tables' => $extraLocalTables,
    ];
}

function extractBaseType(string $def): string
{
    $d = strtolower(trim($def));
    // Ambil tipe data di awal definisi (termasuk enum(...) / decimal(10,2) / varchar(255))
    if (preg_match('/^([a-z]+(?:\s*\([^)]+\))?)/i', $d, $m)) {
        return preg_replace('/\s+/', '', $m[1]);
    }
    return '';
}

function detectDestructiveSql(string $sql): ?string
{
    $patterns = [
        'DROP TABLE'    => '/\bDROP\s+TABLE\b/i',
        'DROP DATABASE' => '/\bDROP\s+DATABASE\b/i',
        'DROP COLUMN'   => '/\bDROP\s+COLUMN\b/i',
        'TRUNCATE'      => '/\bTRUNCATE\b/i',
        'DELETE FROM'   => '/\bDELETE\s+FROM\b/i',
    ];
    foreach ($patterns as $label => $regex) {
        if (preg_match($regex, $sql)) {
            return $label;
        }
    }
    return null;
}

function splitSqlStatements(string $sql): array
{
    // Split sederhana berbasis semicolon di akhir baris atau antar statement
    $lines = explode("\n", str_replace("\r\n", "\n", $sql));
    $clean = [];
    foreach ($lines as $line) {
        $trim = trim($line);
        if ($trim === '' || str_starts_with($trim, '--') || str_starts_with($trim, '#')) continue;
        $clean[] = $line;
    }
    $joined = implode("\n", $clean);
    return array_filter(array_map('trim', explode(';', $joined)));
}

function renderLockScreen(string $error): void
{
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1.0">
      <title>Akses Migrasi Database</title>
      <style>
        body { font-family: system-ui, -apple-system, sans-serif; background: #0f172a; color: #e2e8f0; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; }
        .box { background: #1e293b; border: 1px solid #334155; border-radius: 12px; padding: 28px; width: 100%; max-width: 380px; box-shadow: 0 20px 40px rgba(0,0,0,.4); }
        h2 { margin: 0 0 8px; font-size: 18px; color: #fff; }
        p { margin: 0 0 18px; font-size: 13px; color: #94a3b8; line-height: 1.5; }
        input { width: 100%; box-sizing: border-box; padding: 10px 12px; border-radius: 8px; border: 1px solid #475569; background: #0f172a; color: #fff; font-size: 14px; margin-bottom: 14px; }
        button { width: 100%; padding: 10px; border: none; border-radius: 8px; background: #2563eb; color: #fff; font-weight: 600; cursor: pointer; font-size: 14px; }
        button:hover { background: #1d4ed8; }
        .err { background: #7f1d1d; border: 1px solid #ef4444; color: #fecaca; padding: 8px 12px; border-radius: 6px; font-size: 12.5px; margin-bottom: 14px; }
      </style>
    </head>
    <body>
      <div class="box">
        <h2>Migrasi Database Tersembunyi</h2>
        <p>Masukkan kunci akses migrasi atau login terlebih dahulu sebagai Kaprodi/Dekan di aplikasi utama.</p>
        <?php if ($error !== ''): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <form method="POST">
          <input type="hidden" name="action" value="unlock">
          <input type="password" name="secret_key" placeholder="Kunci akses migrasi..." required autofocus>
          <button type="submit">Buka Tool Migrasi</button>
        </form>
      </div>
    </body>
    </html>
    <?php
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Migrasi &amp; Sinkronisasi Skema Database — <?= htmlspecialchars(DB_NAME) ?></title>
  <style>
    * { box-sizing: border-box; }
    body { font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; padding: 24px; line-height: 1.5; }
    .container { max-width: 1120px; margin: 0 auto; }
    .header { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; margin-bottom: 20px; }
    .header h1 { margin: 0; font-size: 22px; }
    .header p { margin: 4px 0 0; color: #475569; font-size: 13.5px; }
    .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; margin-bottom: 20px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,.04); }
    .card-header { padding: 14px 18px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
    .card-header h3 { margin: 0; font-size: 15px; }
    .card-body { padding: 18px; }
    .btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 7px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; }
    .btn:hover { background: #f8fafc; }
    .btn-primary { background: #2563eb; border-color: #2563eb; color: #fff; }
    .btn-primary:hover { background: #1d4ed8; }
    .btn-success { background: #059669; border-color: #059669; color: #fff; }
    .btn-success:hover { background: #047857; }
    .badge { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 600; }
    .badge-ok { background: #dcfce7; color: #166534; }
    .badge-warn { background: #fef3c7; color: #92400e; }
    .badge-info { background: #dbeafe; color: #1e40af; }
    .badge-err { background: #fee2e2; color: #991b1b; }
    .alert { padding: 12px 16px; border-radius: 8px; margin-bottom: 14px; font-size: 13.5px; }
    .alert-ok { background: #dcfce7; border: 1px solid #86efac; color: #166534; }
    .alert-err { background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; }
    .alert-info { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; }
    table { width: 100%; border-collapse: collapse; font-size: 13px; }
    th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
    th { background: #f8fafc; font-weight: 600; color: #475569; }
    pre { margin: 4px 0 0; padding: 8px 10px; background: #0f172a; color: #e2e8f0; border-radius: 6px; font-size: 11.5px; overflow-x: auto; white-space: pre-wrap; word-break: break-word; }
    textarea, input[type="text"], select { width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 7px; font-size: 13px; font-family: inherit; }
    textarea { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
    .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
    @media (max-width: 820px) { .grid-2 { grid-template-columns: 1fr; } }
  </style>
</head>
<body>
<div class="container">
  <div class="header">
    <div>
      <h1>Tool Migrasi &amp; Sinkronisasi Database (Non-Destruktif)</h1>
      <p>Target Database Aktif: <strong><?= htmlspecialchars(DB_NAME) ?></strong> @ <code><?= htmlspecialchars(DB_HOST) ?></code> &bull; Sumber Skema: <strong><?= htmlspecialchars($sourceLabel) ?></strong></p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <a href="?export_schema=1" class="btn">Export Skema Saat Ini (.sql)</a>
      <?php if (!empty($_SESSION['_migrate_unlocked'])): ?>
        <a href="?logout_migrate=1" class="btn">Kunci Kembali</a>
      <?php endif; ?>
    </div>
  </div>

  <?php foreach ($notices as $n): ?>
    <div class="alert alert-ok"><?= htmlspecialchars($n) ?></div>
  <?php endforeach; ?>
  <?php foreach ($errors as $e): ?>
    <div class="alert alert-err"><?= htmlspecialchars($e) ?></div>
  <?php endforeach; ?>

  <?php if (!empty($execLogs)): ?>
    <div class="card">
      <div class="card-header"><h3>Log Eksekusi Terakhir</h3></div>
      <div class="card-body">
        <?php foreach ($execLogs as $log): ?>
          <div style="margin-bottom:10px;padding:10px;border-radius:6px;border:1px solid <?= $log['ok'] ? '#86efac' : '#fca5a5' ?>;background:<?= $log['ok'] ? '#f0fdf4' : '#fef2f2' ?>;">
            <strong><?= $log['ok'] ? 'BERHASIL' : 'GAGAL' ?>:</strong> <?= htmlspecialchars($log['label']) ?>
            <?php if (!empty($log['error'])): ?>
              <div style="color:#991b1b;font-size:12.5px;margin-top:4px;"><?= htmlspecialchars($log['error']) ?></div>
            <?php endif; ?>
            <pre><?= htmlspecialchars($log['sql']) ?></pre>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endif; ?>

  <!-- 1. PILIH SUMBER SKEMA -->
  <div class="card">
    <div class="card-header">
      <h3>1. Sumber Skema Target (Dari Lokal)</h3>
      <span class="badge badge-info">Aman — Tidak Mengubah Data</span>
    </div>
    <div class="card-body">
      <div class="grid-2">
        <form method="POST" enctype="multipart/form-data">
          <input type="hidden" name="action" value="load_schema">
          <input type="hidden" name="source_mode" value="upload">
          <label style="font-size:13px;font-weight:600;display:block;margin-bottom:6px;">Upload File Skema <code>.sql</code> dari Lokal:</label>
          <input type="file" name="sql_file" accept=".sql,.txt" required style="margin-bottom:10px;">
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="submit" class="btn btn-primary">Muat &amp; Bandingkan File SQL</button>
          </div>
        </form>

        <form method="POST">
          <input type="hidden" name="action" value="load_schema">
          <input type="hidden" name="source_mode" value="paste">
          <label style="font-size:13px;font-weight:600;display:block;margin-bottom:6px;">Atau Paste SQL <code>CREATE TABLE</code>:</label>
          <textarea name="pasted_sql" rows="3" placeholder="CREATE TABLE `contoh` (...);"></textarea>
          <div style="display:flex;gap:8px;margin-top:8px;flex-wrap:wrap;">
            <button type="submit" class="btn">Muat SQL Paste</button>
          </div>
        </form>
      </div>
      <?php if (isset($_SESSION['_migrate_custom_sql'])): ?>
        <form method="POST" style="margin-top:12px;">
          <input type="hidden" name="action" value="load_schema">
          <input type="hidden" name="source_mode" value="default">
          <button type="submit" class="btn">Kembali Gunakan <code>database/ppepp.sql</code></button>
        </form>
      <?php endif; ?>
    </div>
  </div>

  <!-- 2. HASIL DIFF SKEMA NON-DESTRUKTIF -->
  <div class="card">
    <div class="card-header">
      <h3>2. Perbandingan Skema (Preview Perubahan Aman)</h3>
      <div>
        <span class="badge badge-ok"><?= count($diffPlan['synced']) ?> Tabel Sinkron</span>
        <span class="badge <?= count($diffPlan['operations']) > 0 ? 'badge-warn' : 'badge-ok' ?>">
          <?= count($diffPlan['operations']) ?> Perbedaan Ditemukan
        </span>
      </div>
    </div>
    <div class="card-body">
      <?php if (empty($diffPlan['operations'])): ?>
        <div class="alert alert-ok" style="margin-bottom:0;">
          Seluruh tabel dan kolom di database <strong><?= htmlspecialchars(DB_NAME) ?></strong> sudah sinkron dengan skema target. Tidak ada perubahan yang perlu dijalankan.
        </div>
      <?php else: ?>
        <div class="alert alert-info">
          Centang perubahan yang ingin diterapkan. Operasi bertanda <strong>Aman</strong> hanya menambah tabel/kolom/index baru tanpa menyentuh isi data. Operasi <strong>Review</strong> mengubah tipe kolom (tidak dicentang otomatis).
        </div>
        <form method="POST" onsubmit="return confirm('Terapkan perubahan skema yang dicentang? Data lama tetap dipertahankan.');">
          <input type="hidden" name="action" value="apply_sync">
          <div style="margin-bottom:12px;max-width:460px;">
            <label style="font-size:12.5px;font-weight:600;display:block;margin-bottom:4px;">Catatan Revisi (untuk riwayat):</label>
            <input type="text" name="revision_note" value="Sync Skema <?= date('d/m/Y H:i') ?>" required>
          </div>
          <table>
            <thead>
              <tr>
                <th style="width:36px;"><input type="checkbox" id="chkAllOps" checked onchange="document.querySelectorAll('.op-chk').forEach(c => c.checked = this.checked);"></th>
                <th style="width:110px;">Kategori</th>
                <th>Detail &amp; Query SQL</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($diffPlan['operations'] as $op): ?>
              <tr>
                <td>
                  <input type="checkbox" class="op-chk" name="ops[]" value="<?= htmlspecialchars($op['id']) ?>" <?= $op['checked'] ? 'checked' : '' ?>>
                </td>
                <td>
                  <span class="badge <?= $op['risk'] === 'safe' ? 'badge-ok' : 'badge-warn' ?>">
                    <?= $op['risk'] === 'safe' ? 'Aman' : 'Review' ?>
                  </span>
                </td>
                <td>
                  <div style="font-weight:600;"><?= htmlspecialchars($op['label']) ?></div>
                  <pre><?= htmlspecialchars($op['sql']) ?></pre>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <div style="margin-top:14px;display:flex;justify-content:flex-end;">
            <button type="submit" class="btn btn-success">Jalankan Migrasi Aman Terpilih</button>
          </div>
        </form>
      <?php endif; ?>

      <?php if (!empty($diffPlan['extra_tables'])): ?>
        <div style="margin-top:14px;font-size:12.5px;color:#475569;">
          <strong>Tabel tambahan yang hanya ada di database ini (tidak disentuh):</strong>
          <?= htmlspecialchars(implode(', ', $diffPlan['extra_tables'])) ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- 3. RUNNER REVISI SQL BERTAHAP UNTUK UPDATE BERIKUTNYA -->
  <div class="card">
    <div class="card-header">
      <h3>3. Jalankan Revisi SQL Bertahap (Untuk Update Berikutnya)</h3>
      <span class="badge badge-info">Proteksi Anti-DROP / Anti-DELETE Aktif</span>
    </div>
    <div class="card-body">
      <form method="POST" onsubmit="return confirm('Jalankan skrip revisi SQL ini?');">
        <input type="hidden" name="action" value="run_revision_sql">
        <div style="margin-bottom:10px;">
          <label style="font-size:13px;font-weight:600;display:block;margin-bottom:4px;">Nama / Versi Revisi:</label>
          <input type="text" name="rev_name" placeholder="Misal: Revisi v1.2 - Tambah kolom catatan_dekan di evaluasi" required>
        </div>
        <div style="margin-bottom:12px;">
          <label style="font-size:13px;font-weight:600;display:block;margin-bottom:4px;">Query SQL Revisi (pisahkan dengan titik koma <code>;</code>):</label>
          <textarea name="rev_sql" rows="5" placeholder="ALTER TABLE `evaluasi` ADD COLUMN `catatan_dekan` TEXT NULL;" required></textarea>
        </div>
        <button type="submit" class="btn btn-primary">Jalankan Revisi SQL Aman</button>
      </form>
    </div>
  </div>

  <!-- 4. RIWAYAT MIGRASI -->
  <div class="card">
    <div class="card-header">
      <h3>4. Riwayat Migrasi (<code>_db_migrations</code>)</h3>
      <span class="badge badge-info"><?= count($history) ?> Catatan</span>
    </div>
    <div class="card-body" style="padding:0;">
      <?php if (empty($history)): ?>
        <div style="padding:18px;color:#64748b;font-size:13px;">Belum ada riwayat migrasi yang dicatat.</div>
      <?php else: ?>
        <table>
          <thead>
            <tr>
              <th style="width:50px;">#</th>
              <th>Deskripsi Revisi</th>
              <th style="width:100px;">Status</th>
              <th style="width:160px;">Waktu</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($history as $h): ?>
            <tr>
              <td><?= (int)$h['id'] ?></td>
              <td>
                <div style="font-weight:600;"><?= htmlspecialchars($h['description']) ?></div>
                <?php if (!empty($h['sql_executed'])): ?>
                  <details style="margin-top:4px;">
                    <summary style="cursor:pointer;font-size:12px;color:#2563eb;">Lihat SQL</summary>
                    <pre><?= htmlspecialchars($h['sql_executed']) ?></pre>
                  </details>
                <?php endif; ?>
              </td>
              <td>
                <span class="badge <?= $h['status'] === 'success' ? 'badge-ok' : ($h['status'] === 'partial' ? 'badge-warn' : 'badge-err') ?>">
                  <?= htmlspecialchars($h['status']) ?>
                </span>
              </td>
              <td style="font-size:12px;color:#475569;"><?= htmlspecialchars($h['executed_at']) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
