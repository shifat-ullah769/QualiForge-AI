<?php
// Startup diagnostics for the MySQL connection. Never prints the password.
$url = getenv('DATABASE_URL') ?: '';
if ($url !== '') {
    $p = parse_url($url) ?: [];
    $cfg = ['source' => 'DATABASE_URL', 'host' => $p['host'] ?? '', 'port' => (int) ($p['port'] ?? 3306),
        'database' => ltrim($p['path'] ?? '', '/'), 'username' => urldecode($p['user'] ?? ''), 'password' => urldecode($p['pass'] ?? '')];
} else {
    $cfg = ['source' => 'DB_* variables', 'host' => getenv('DB_HOST') ?: '', 'port' => (int) (getenv('DB_PORT') ?: 3306),
        'database' => getenv('DB_DATABASE') ?: '', 'username' => getenv('DB_USERNAME') ?: '', 'password' => getenv('DB_PASSWORD') ?: ''];
}
$pw = $cfg['password'];
$checks = [
    'length' => strlen($pw),
    'leading_or_trailing_whitespace' => $pw !== trim($pw) ? 'YES (remove the spaces/newline)' : 'no',
    'looks_like_a_url_or_contains_@' => (str_contains($pw, '://') || str_contains($pw, '@')) ? 'YES (paste only the password)' : 'no',
    'non_ascii_characters' => preg_match('/[^\x20-\x7E]/', $pw) ? 'YES (invisible/odd characters)' : 'no',
];
foreach (['source', 'host', 'port', 'database', 'username'] as $k) {
    fwrite(STDERR, sprintf("  %-32s %s\n", $k . ':', $cfg[$k]));
    if ($k === 'username' && $cfg[$k] !== trim($cfg[$k])) {
        fwrite(STDERR, "  username has leading/trailing whitespace!\n");
    }
}
foreach ($checks as $k => $v) {
    fwrite(STDERR, sprintf("  password %-23s %s\n", $k . ':', $v));
}
$ca = getenv('MYSQL_ATTR_SSL_CA');
$opts = [PDO::ATTR_TIMEOUT => 10, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
if ($ca) {
    $opts[PDO::MYSQL_ATTR_SSL_CA] = $ca;
}
try {
    new PDO("mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']}", $cfg['username'], $pw, $opts);
    fwrite(STDERR, "  direct test connection: OK (the problem is elsewhere)\n");
} catch (Throwable $e) {
    // MySQL error messages never contain the password.
    fwrite(STDERR, "  server said: " . preg_replace('/\s+/', ' ', $e->getMessage()) . "\n");
}
