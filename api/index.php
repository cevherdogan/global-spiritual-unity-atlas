<?php
declare(strict_types=1);

/* Small same-origin API for the Hostinger PHP/SQLite membership foundation. */
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if (PHP_SAPI !== 'cli') {
    session_name('atlas_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/spiritual-unity-atlas/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    session_start();
}

function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(int $status, string $message): never
{
    respond($status, ['ok' => false, 'message' => $message]);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $private = getenv('ATLAS_PRIVATE_DIR') ?: dirname(__DIR__, 5) . '/atlas-private';
    if (!is_dir($private) && !mkdir($private, 0700, true) && !is_dir($private)) {
        fail(503, 'Membership services are not configured on this server.');
    }
    $resolvedPrivate = realpath($private);
    $documentRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($resolvedPrivate && $documentRoot && ($resolvedPrivate === $documentRoot || str_starts_with($resolvedPrivate, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
        fail(503, 'The private membership directory must be outside the public website folder.');
    }
    @chmod($private, 0700);
    $keyFile = $private . '/app.key';
    if (!is_file($keyFile)) {
        $newKey = bin2hex(random_bytes(32));
        if (@file_put_contents($keyFile, $newKey, LOCK_EX) === false) fail(503, 'Membership services are not configured on this server.');
        @chmod($keyFile, 0600);
    }
    @chmod($keyFile, 0600);

    try {
        $pdo = new PDO('sqlite:' . $private . '/atlas.sqlite3', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        @chmod($private . '/atlas.sqlite3', 0600);
        initialize($pdo);
    } catch (Throwable $e) {
        error_log('Atlas membership database unavailable: ' . $e->getMessage());
        fail(503, 'Membership services are temporarily unavailable.');
    }
    return $pdo;
}

function initialize(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id TEXT PRIMARY KEY,
        email TEXT NOT NULL UNIQUE,
        password_hash TEXT NOT NULL,
        preferred_language TEXT NOT NULL DEFAULT 'en' CHECK (preferred_language IN ('en','tr')),
        plan_interest TEXT NOT NULL DEFAULT 'explorer' CHECK (plan_interest IN ('explorer','member','researcher')),
        created_at TEXT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_roles (
        user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        role TEXT NOT NULL CHECK (role IN ('member','editor','admin')),
        granted_at TEXT NOT NULL,
        granted_by TEXT,
        PRIMARY KEY (user_id, role)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS subscriptions (
        user_id TEXT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
        plan TEXT NOT NULL DEFAULT 'explorer' CHECK (plan IN ('explorer','member','researcher')),
        status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','inactive','past_due','canceled')),
        source TEXT NOT NULL DEFAULT 'free',
        updated_at TEXT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS reading_paths (
        id TEXT PRIMARY KEY,
        user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        title TEXT NOT NULL,
        items_json TEXT NOT NULL,
        created_at TEXT NOT NULL,
        UNIQUE (user_id, title)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS research_collections (
        id TEXT PRIMARY KEY,
        user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        title TEXT NOT NULL,
        notes TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_limits (
        email_key TEXT PRIMARY KEY,
        failures INTEGER NOT NULL DEFAULT 0,
        window_started INTEGER NOT NULL,
        blocked_until INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        actor_id TEXT,
        subject_id TEXT,
        action TEXT NOT NULL,
        detail TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    )");
}

function nowUtc(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
function newId(): string { return bin2hex(random_bytes(16)); }

function currentUser(PDO $pdo): ?array
{
    $id = $_SESSION['uid'] ?? null;
    if (!is_string($id)) return null;
    $stmt = $pdo->prepare('SELECT id,email,preferred_language,plan_interest,created_at FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch();
    if (!$user) { unset($_SESSION['uid']); return null; }
    $roles = $pdo->prepare('SELECT role FROM user_roles WHERE user_id = ? ORDER BY role');
    $roles->execute([$id]);
    $user['roles'] = array_column($roles->fetchAll(), 'role');
    $sub = $pdo->prepare('SELECT plan,status,source FROM subscriptions WHERE user_id = ?');
    $sub->execute([$id]);
    $user['subscription'] = $sub->fetch() ?: ['plan' => 'explorer', 'status' => 'active', 'source' => 'free'];
    return $user;
}

function requireUser(PDO $pdo): array
{
    $user = currentUser($pdo);
    if (!$user) fail(401, 'Sign in to continue.');
    return $user;
}

function hasRole(array $user, string $role): bool
{
    return in_array('admin', $user['roles'], true) || in_array($role, $user['roles'], true);
}

function hasFeature(array $user, string $feature): bool
{
    if (in_array('admin', $user['roles'], true)) return true;
    if (($user['subscription']['status'] ?? '') !== 'active') return false;
    $levels = ['explorer' => 0, 'member' => 1, 'researcher' => 2];
    $required = ['atlas.read' => 0, 'saved_paths' => 1, 'research_collections' => 2][$feature] ?? 99;
    $actual = $levels[$user['subscription']['plan'] ?? 'explorer'] ?? 0;
    return $actual >= $required;
}

function csrfCheck(): void
{
    $given = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $known = $_SESSION['csrf'] ?? '';
    if (!is_string($given) || !is_string($known) || $known === '' || !hash_equals($known, $given)) {
        fail(403, 'Refresh this page and try again.');
    }
}

function jsonBody(): array
{
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) fail(413, 'Request is too large.');
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) fail(415, 'Use the JSON request format.');
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if (strlen($raw ?: '') > 8192) fail(413, 'Request is too large.');
    $body = json_decode($raw ?: '', true);
    if (!is_array($body)) fail(400, 'Check the submitted information and try again.');
    return $body;
}

function emailKey(string $email): string
{
    $private = getenv('ATLAS_PRIVATE_DIR') ?: dirname(__DIR__, 5) . '/atlas-private';
    $key = trim((string)@file_get_contents($private . '/app.key'));
    return hash_hmac('sha256', $email, $key);
}

function authRateLimit(PDO $pdo, string $email): void
{
    $key = emailKey($email);
    $now = time();
    $pdo->prepare('DELETE FROM auth_limits WHERE blocked_until < ? AND window_started < ?')->execute([$now,$now-86400]);
    $s = $pdo->prepare('SELECT failures,window_started,blocked_until FROM auth_limits WHERE email_key=?');
    $s->execute([$key]);
    $row = $s->fetch();
    if ($row && (int)$row['blocked_until'] > $now) fail(429, 'Too many attempts. Please wait and try again.');
    if ($row && $now - (int)$row['window_started'] > 900) {
        $pdo->prepare('DELETE FROM auth_limits WHERE email_key=?')->execute([$key]);
    }
}

function authFailure(PDO $pdo, string $email): void
{
    $key = emailKey($email);
    $now = time();
    $pdo->prepare("INSERT INTO auth_limits (email_key,failures,window_started,blocked_until) VALUES (?,1,?,0)
        ON CONFLICT(email_key) DO UPDATE SET
        failures = CASE WHEN ? - window_started > 900 THEN 1 ELSE failures + 1 END,
        window_started = CASE WHEN ? - window_started > 900 THEN ? ELSE window_started END,
        blocked_until = CASE WHEN (CASE WHEN ? - window_started > 900 THEN 1 ELSE failures + 1 END) >= 8 THEN ? + 900 ELSE blocked_until END")
        ->execute([$key,$now,$now,$now,$now,$now,$now]);
}

function setUserSession(string $userId): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = $userId;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function requireFeature(PDO $pdo, string $feature): array
{
    $user = requireUser($pdo);
    if (!hasRole($user, 'member') || !hasFeature($user, $feature)) {
        fail(403, 'This feature needs an active plan that includes it. The checkout flow is not available yet.');
    }
    return $user;
}

function route(PDO $pdo): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = trim((string)($_GET['route'] ?? ''), '/');
    if ($path === '') fail(404, 'That membership route was not found.');

    if ($method === 'GET' && $path === 'session') {
        if (!isset($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
        $user = currentUser($pdo);
        respond(200, ['ok' => true, 'csrf' => $_SESSION['csrf'], 'user' => $user]);
    }
    if ($method === 'GET' && $path === 'plans') {
        respond(200, ['ok' => true, 'plans' => [
            ['id'=>'explorer','name'=>'Explorer','price'=>'Free','features'=>['Public atlas and archive','Map, search, and comparison method']],
            ['id'=>'member','name'=>'Member','price'=>'Coming soon','features'=>['Everything in Explorer','Private saved reading paths']],
            ['id'=>'researcher','name'=>'Researcher','price'=>'Coming soon','features'=>['Everything in Member','Private research collections and notes']],
        ], 'checkout' => 'placeholder']);
    }

    if ($method === 'POST') csrfCheck();
    if ($method === 'POST' && $path === 'register') {
        $body = jsonBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $password = (string)($body['password'] ?? '');
        $lang = ($body['language'] ?? '') === 'tr' ? 'tr' : 'en';
        $interest = (string)($body['plan'] ?? 'explorer');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) fail(422, 'Enter a valid email address.');
        if (strlen($password) < 12 || strlen($password) > 1024) fail(422, 'Use a password with at least 12 characters.');
        if (!in_array($interest, ['explorer','member','researcher'], true)) fail(422, 'Choose one of the listed plans.');
        $id = newId();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO users(id,email,password_hash,preferred_language,plan_interest,created_at) VALUES(?,?,?,?,?,?)')
                ->execute([$id,$email,password_hash($password, PASSWORD_DEFAULT),$lang,$interest,nowUtc()]);
            $pdo->prepare('INSERT INTO user_roles(user_id,role,granted_at) VALUES(?,?,?)')->execute([$id,'member',nowUtc()]);
            $pdo->prepare('INSERT INTO subscriptions(user_id,plan,status,source,updated_at) VALUES(?,?,?,?,?)')->execute([$id,'explorer','active','free',nowUtc()]);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e->getCode() === '23000') fail(409, 'An account with that email already exists. Sign in instead.');
            throw $e;
        }
        setUserSession($id);
        respond(201, ['ok'=>true,'message'=>'Your Explorer account is ready. Selected paid plans stay pending until checkout is connected.','user'=>currentUser($pdo)]);
    }
    if ($method === 'POST' && $path === 'login') {
        $body = jsonBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $password = (string)($body['password'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) > 1024) fail(422, 'Check your email and password.');
        authRateLimit($pdo,$email);
        $stmt = $pdo->prepare('SELECT id,password_hash FROM users WHERE email=?');
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        if (!$row || !password_verify($password, $row['password_hash'])) {
            authFailure($pdo,$email);
            fail(401, 'Email or password did not match.');
        }
        $pdo->prepare('DELETE FROM auth_limits WHERE email_key=?')->execute([emailKey($email)]);
        setUserSession($row['id']);
        respond(200, ['ok'=>true,'message'=>'You are signed in.','user'=>currentUser($pdo)]);
    }
    if ($method === 'POST' && $path === 'logout') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', ['expires'=>time()-42000,'path'=>$params['path'],'secure'=>$params['secure'],'httponly'=>true,'samesite'=>'Strict']);
        }
        session_destroy();
        respond(200,['ok'=>true,'message'=>'You are signed out.']);
    }
    if ($method === 'POST' && $path === 'plan-interest') {
        $user = requireUser($pdo);
        $body = jsonBody();
        $plan = (string)($body['plan'] ?? '');
        if (!in_array($plan,['explorer','member','researcher'],true)) fail(422,'Choose a listed plan.');
        $pdo->prepare('UPDATE users SET plan_interest=? WHERE id=?')->execute([$plan,$user['id']]);
        respond(200,['ok'=>true,'message'=>'Your interest is saved. No payment was taken; checkout is not connected yet.','user'=>currentUser($pdo)]);
    }
    if ($method === 'GET' && $path === 'reading-paths') {
        $user = requireFeature($pdo,'saved_paths');
        $s=$pdo->prepare('SELECT id,title,items_json,created_at FROM reading_paths WHERE user_id=? ORDER BY created_at DESC');$s->execute([$user['id']]);
        respond(200,['ok'=>true,'items'=>array_map(static function($r){$r['items']=json_decode($r['items_json'],true) ?: [];unset($r['items_json']);return $r;},$s->fetchAll())]);
    }
    if ($method === 'POST' && $path === 'reading-paths') {
        $user=requireFeature($pdo,'saved_paths');$body=jsonBody();
        $title=trim((string)($body['title']??''));$items=$body['items']??[];
        if ($title===''||strlen($title)>120||!is_array($items)||count($items)>30) fail(422,'Add a short title and up to 30 entries.');
        $clean=[];foreach($items as $item){if(!is_string($item)||!preg_match('/^[a-z0-9_-]{1,80}$/i',$item))fail(422,'A reading path entry is invalid.');$clean[]=$item;}
        $id=newId();$pdo->prepare('INSERT INTO reading_paths(id,user_id,title,items_json,created_at) VALUES(?,?,?,?,?)')->execute([$id,$user['id'],$title,json_encode($clean),nowUtc()]);
        respond(201,['ok'=>true,'message'=>'Private reading path saved.','id'=>$id]);
    }
    if ($method === 'DELETE' && $path === 'reading-paths') {
        csrfCheck();$user=requireFeature($pdo,'saved_paths');$body=jsonBody();$id=(string)($body['id']??'');
        $pdo->prepare('DELETE FROM reading_paths WHERE id=? AND user_id=?')->execute([$id,$user['id']]);respond(200,['ok'=>true,'message'=>'Reading path removed.']);
    }
    if ($method === 'GET' && $path === 'research-collections') {
        $user=requireFeature($pdo,'research_collections');$s=$pdo->prepare('SELECT id,title,notes,created_at FROM research_collections WHERE user_id=? ORDER BY created_at DESC');$s->execute([$user['id']]);respond(200,['ok'=>true,'items'=>$s->fetchAll()]);
    }
    if ($method === 'POST' && $path === 'research-collections') {
        $user=requireFeature($pdo,'research_collections');$body=jsonBody();$title=trim((string)($body['title']??''));$notes=trim((string)($body['notes']??''));
        if($title===''||strlen($title)>120||strlen($notes)>4000)fail(422,'Use a title of up to 120 characters and notes up to 4,000 characters.');
        $id=newId();$pdo->prepare('INSERT INTO research_collections(id,user_id,title,notes,created_at) VALUES(?,?,?,?,?)')->execute([$id,$user['id'],$title,$notes,nowUtc()]);respond(201,['ok'=>true,'message'=>'Private research collection saved.','id'=>$id]);
    }
    if ($method === 'POST' && $path === 'checkout') {
        requireUser($pdo);
        respond(501,['ok'=>false,'checkout'=>'placeholder','message'=>'Stripe is not connected. No card details are collected and no payment is taken.']);
    }
    fail(404,'That membership route was not found.');
}

if (PHP_SAPI !== 'cli') {
    $host = strtolower((string)($_SERVER['SERVER_NAME'] ?? ''));
    $isLocal = in_array($host, ['localhost','127.0.0.1','::1'], true);
    if (!$https && !$isLocal) fail(400, 'Membership accounts require a secure HTTPS connection.');
    if ($https) header('Strict-Transport-Security: max-age=31536000');
    try {
        route(db());
    } catch (Throwable $e) {
        error_log('Atlas API request failed: ' . $e->getMessage());
        fail(500,'The request could not be completed.');
    }
}
