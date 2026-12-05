<?php
declare(strict_types=1);
function start_auth(): void {
 if(session_status()===PHP_SESSION_ACTIVE)return;
 ini_set('session.use_strict_mode','1');session_name('tracelock_session');
 session_set_cookie_params(['httponly'=>true,'secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off','samesite'=>'Strict','path'=>'/']);session_start();
 if(!isset($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));
}
function is_admin(): bool{return !empty($_SESSION['admin']);}
function csrf_ok(string $token): bool{return hash_equals($_SESSION['csrf']??'', $token)&&$token!=='';}
function require_dashboard(array $cfg): void {
 start_auth(); if(is_admin())return;
 $error='';
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!csrf_ok((string)($_POST['csrf']??'')))$error='Invalid session. Reload the page.';
  elseif(empty($cfg['admin_password_hash']))$error='Configure the administrator password hash first.';
  elseif(password_verify((string)($_POST['password']??''),$cfg['admin_password_hash'])){session_regenerate_id(true);$_SESSION['admin']=true;$_SESSION['csrf']=bin2hex(random_bytes(32));header('Location: index.php');exit;}
  else {usleep(500000);$error='Invalid password.';}
 }
 header('Content-Type: text/html; charset=utf-8');header('Cache-Control: no-store');
 echo '<!doctype html><html lang="en"><meta name="viewport" content="width=device-width, initial-scale=1"><title>TraceLock | Sign in</title><style>body{background:#090d11;color:#e5edf3;font:15px system-ui;display:grid;place-items:center;min-height:95vh}main{width:min(360px,85vw);padding:28px;background:#111820;border:1px solid #26333d;border-radius:10px}h1{font-size:24px}p{color:#93a3b2;line-height:1.5}input,button{box-sizing:border-box;width:100%;padding:12px;margin-top:12px;background:#090d11;color:#e5edf3;border:1px solid #26333d;border-radius:6px}button{background:#4fd1c5;color:#092422;font-weight:bold;cursor:pointer}</style><main><h1>TraceLock</h1><p>Security operations · Administrator access</p><form method="post"><input type="hidden" name="csrf" value="'.htmlspecialchars($_SESSION['csrf'],ENT_QUOTES).'"><label>Administrator password<input type="password" name="password" required autocomplete="current-password"></label><button>Sign in</button></form><p role="alert">'.htmlspecialchars($error ?: (empty($cfg['admin_password_hash'])?'Administrator password not configured. See README.':''),ENT_QUOTES).'</p><p style="margin-top:14px;padding:10px 12px;background:#090d11;border:1px solid #26333d;border-radius:6px;font-size:13px;color:#93a3b2;">Demo password: <code style="color:#4fd1c5;font-weight:bold;">tracelock123</code></p></main></html>';exit;
}
