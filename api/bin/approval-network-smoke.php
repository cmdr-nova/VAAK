<?php
declare(strict_types=1);
putenv('APPROVAL_REFERENCE_SETUP_ONLY=1');
require __DIR__.'/registration-approvals-reference.php';
$checks=[];
$path=tempnam(sys_get_temp_dir(),'approval-list-');
try {
    putenv('VAAK_VPN_CIDR_FILE');
    check(ap_registration_vpn_hint('192.0.2.1')===null,'missing list');
    putenv('VAAK_VPN_CIDR_FILE='.$path);
    file_put_contents($path,"# fixture\n192.0.2.128/25\n");
    check(ap_registration_vpn_hint('192.0.2.128')==='match','first included');
    check(ap_registration_vpn_hint('192.0.2.127')==='miss','last excluded');
    check(ap_registration_vpn_hint('2001:db8::1')===null,'absent family');
    file_put_contents($path,"2001:db8::/48\n",FILE_APPEND);
    check(ap_registration_vpn_hint('2001:db8::1')==='match','v6');
    touch($path,time()-8*86400);
    check(ap_registration_vpn_hint('192.0.2.128')===null,'expired feed');
    file_put_contents($path,"192.0.2.128/25\n0.0.0.0/0\n");
    check(ap_registration_vpn_hint('192.0.2.128')===null,'malformed feed after match');
    putenv('VAAK_TRUSTED_PROXIES=127.0.0.1');
    $_SERVER['REMOTE_ADDR']='198.51.100.8';
    $_SERVER['HTTP_X_FORWARDED_FOR']='192.0.2.128';
    check(ap_client_ip()==='198.51.100.8','untrusted sender');
    $approval_db=new PDO('sqlite::memory:');
    $approval_db->exec('CREATE TABLE ap_registration_applications(id INTEGER PRIMARY KEY,username TEXT,email TEXT,status TEXT,created_at TEXT,decided_at TEXT)');
    ap_registration_approvals_schema($approval_db);
    ap_registration_approvals_schema($approval_db);
    $approval_db->exec("INSERT INTO ap_registration_applications(username,status,application_ip,vpn_hint) VALUES ('old','approved','192.0.2.128','match'),('new','pending',NULL,NULL)");
    $approval_db->exec("CREATE TABLE ap_users(id INTEGER PRIMARY KEY,username TEXT,is_admin INTEGER,disabled_at TEXT); INSERT INTO ap_users VALUES(1,'admin',1,NULL)");
    $_SESSION=['vaak_user_id'=>1];
    $rows=ap_registration_applications_list();
    check(count($rows)===2 && array_column($rows,'application_ip')===[null,null] && array_column($rows,'vpn_hint')===[null,null],'old and decided rows');
    echo count($checks)." approval network checks passed\n";
} finally {
    unlink($path);
}
