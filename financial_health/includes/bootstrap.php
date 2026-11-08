<?php
require_once __DIR__.'/../../assets/functions.php';
if (!isVerified()) { http_response_code(403); exit('Sign in required'); }
$bsid = (string)request('bsid','');
$bookId = (int)encryptor('decrypt',$bsid);
$book = $bookId > 0 ? bookFind($bookId) : null;
if (!$book || (int)$book->id !== $bookId) { http_response_code(404); exit('Book not found'); }
$userId = (int)(auth()->id ?? 0);
$owner = (int)($book->user_id ?? 0) === $userId;
$member = prepared_statements('SELECT id FROM cashbook_book_users WHERE book_id=? AND user_id=? LIMIT 1','ii',[$bookId,$userId])->num_rows > 0;
$super = hasRole(['superadministrator']);
if (!$owner && !$member && !$super) { http_response_code(403); exit('Book access denied'); }
if (!$owner && !hasRole(['owner','partner','superadministrator'])) {
 http_response_code(403); exit('Financial management requires owner or partner role');
}
$canEdit = $owner || $super || ($member && hasRole(['owner','partner']));
if (empty($_SESSION['kh_fh_csrf'])) $_SESSION['kh_fh_csrf'] = bin2hex(random_bytes(32));
function fhEsc($v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function fhAmount($v): string { return number_format((float)$v,2); }
function fhMoney($v): float {
 if (!is_scalar($v) || !is_numeric($v) || !is_finite((float)$v) || (float)$v < 0 || (float)$v > 99999999999999) {
  throw new InvalidArgumentException('Enter a valid non-negative amount');
 }
 return round((float)$v,2);
}
function fhDate($v): string {
 $v = (string)$v; $d = DateTimeImmutable::createFromFormat('!Y-m-d',$v);
 if (!$d || $d->format('Y-m-d')!==$v) throw new InvalidArgumentException('Invalid date');
 return $v;
}
function fhAudit(int $bookId,string $entity,int $id,string $action,?array $before,?array $after,int $userId): void {
 prepared_statements('INSERT INTO cashbook_financial_audit (book_id,entity_type,entity_id,action,before_json,after_json,user_id) VALUES (?,?,?,?,?,?,?)','isisssi',
 [$bookId,$entity,$id,$action,$before?json_encode($before):null,$after?json_encode($after):null,$userId]);
}
function fhRecord(string $table,int $id,int $bookId): ?array {
 $r=prepared_statements("SELECT * FROM `$table` WHERE id=? AND book_id=? LIMIT 1",'ii',[$id,$bookId]);
 return $r->fetch_assoc() ?: null;
}
function fhPostGuard(): void {
 global $canEdit;
 if (!$canEdit) throw new RuntimeException('Editing is not permitted');
 if (!hash_equals((string)($_SESSION['kh_fh_csrf']??''),(string)($_POST['csrf']??''))) throw new RuntimeException('Invalid security token');
}
function fhRedirect(string $bsid,string $tab): void {
 header('Location: ../?'.http_build_query(['bsid'=>$bsid,'tab'=>$tab])); exit;
}
