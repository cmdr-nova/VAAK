<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
require_once __DIR__.'/ap-agent-registration.php';
function agent_reg_response(int $status, array $data): never {
    http_response_code($status); echo agent_reg_json($data); exit;
}
if (!agent_reg_enabled()) agent_reg_response(404,['error'=>'Unavailable.']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); agent_reg_response(405,['error'=>'POST required.']);
}
if (strtolower((string)($_SERVER['HTTPS'] ?? '')) !== 'on') agent_reg_response(403,['error'=>'HTTPS required.']);
if (strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json')
    agent_reg_response(415,['error'=>'JSON required.']);
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > AGENT_REG_BODY_MAX) agent_reg_response(413,['error'=>'Request too large.']);
require_once __DIR__.'/ap-registration-approvals.php';
require_once __DIR__.'/ap-redis.php';
try {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $global = ap_redis_rate_count('agent-registration:all',900);
    if ($global === null || $global > 120) agent_reg_response(429,['error'=>'Temporarily unavailable.']);
    $count = ap_redis_rate_count('agent-registration:ip:'.hash('sha256',$ip),900);
    if ($count === null || $count > 12) agent_reg_response(429,['error'=>'Temporarily unavailable.']);
    $raw=file_get_contents('php://input',false,null,0,AGENT_REG_BODY_MAX+1);
    agent_reg_require(is_string($raw));
    $envelope=agent_reg_envelope($raw,time());
    $result=agent_reg_apply(ap_db(),$envelope,time());
    agent_reg_response(200,$result);
} catch (DomainException | JsonException $e) {
    agent_reg_response(400,['error'=>'Request not accepted.']);
} catch (Throwable $e) {
    // Do not log request contents, signatures, credentials, or exception messages.
    error_log('[agent-registration] request failed');
    agent_reg_response(503,['error'=>'Temporarily unavailable.']);
}
