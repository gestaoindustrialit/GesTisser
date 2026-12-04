<?php
declare(strict_types=1);
require_once __DIR__.'/../crm_migrations.php';

if (!extension_loaded('pdo_sqlite')) { echo "SKIP pdo_sqlite unavailable\n"; exit(0); }
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,name TEXT,is_admin INTEGER DEFAULT 0,is_active INTEGER DEFAULT 1,access_profile TEXT)');
$pdo->exec('CREATE TABLE erp_customers(id INTEGER PRIMARY KEY,name TEXT,country TEXT,is_active INTEGER DEFAULT 1)');
$pdo->exec('CREATE TABLE erp_permissions(id INTEGER PRIMARY KEY AUTOINCREMENT,code TEXT UNIQUE,label TEXT,description TEXT)');
$pdo->exec('CREATE TABLE erp_user_permissions(user_id INTEGER,permission_code TEXT,is_allowed INTEGER,PRIMARY KEY(user_id,permission_code))');
$pdo->exec('CREATE TABLE erp_role_permissions(profile TEXT,permission_code TEXT,PRIMARY KEY(profile,permission_code))');
$pdo->exec("INSERT INTO users(id,name,is_admin,is_active,access_profile) VALUES(1,'Ana',0,1,'Comercial'),(2,'Bruno',0,1,'Comercial'),(3,'Admin',1,1,'Admin')");
function gt_erp_user_can(PDO $pdo,array $user,string $permission): bool {if((int)$user['is_admin']===1)return true;$s=$pdo->prepare('SELECT is_allowed FROM erp_user_permissions WHERE user_id=? AND permission_code=?');$s->execute([$user['id'],$permission]);return (bool)$s->fetchColumn();}
crm_run_migrations($pdo);require_once __DIR__.'/../app/Services/CrmService.php';
$pdo->exec("INSERT INTO erp_user_permissions(user_id,permission_code,is_allowed) VALUES(1,'crm.view',1)");
$ana=['id'=>1,'name'=>'Ana','is_admin'=>0,'access_profile'=>'Comercial'];$service=new CrmService($pdo,$ana);
$private=$service->saveLead(['company'=>'Lead privado']);
$pdo->exec("INSERT INTO crm_leads(company,created_by,assigned_to,visibility) VALUES('Partilhado',2,2,'shared'),('Outro privado',2,2,'private')");
$leads=$service->leads();if(count($leads)!==2)throw new RuntimeException('A política de visibilidade de leads falhou.');
$pdo->exec("INSERT INTO crm_opportunities(title,stage,estimated_value,probability,assigned_to,created_by) VALUES('Negócio','NEW',1000,10,1,1)");$oid=(int)$pdo->lastInsertId();$service->moveOpportunity($oid,'NEGOTIATION');
$row=$pdo->query('SELECT stage,probability FROM crm_opportunities WHERE id='.$oid)->fetch();if($row['stage']!=='NEGOTIATION'||(int)$row['probability']!==80)throw new RuntimeException('Movimento ou probabilidade do pipeline falhou.');
if((int)$pdo->query('SELECT COUNT(*) FROM crm_stage_history')->fetchColumn()!==1)throw new RuntimeException('Auditoria do pipeline não foi gravada.');
echo "OK CRM: migração, privacidade e auditoria de pipeline\n";

require_once __DIR__.'/../app/Services/CrmContactImport.php';
function crm_test_contacts_csv(string $data): array
{
    $file = tempnam(sys_get_temp_dir(), 'crm_contacts_');
    try {
        file_put_contents($file, $data);
        return CrmContactImport::read($file);
    } finally {
        unlink($file);
    }
}

$header = "\xEF\xBB\xBF".implode(';', CrmContactImport::LEGACY_HEADERS)."\r\n";
$csv = $header."Inês Silva;Empresa A;Compras;;ines@example.com;;+351 910 000 000;\"Nota; comercial\r\nSegunda linha\"\r\n"
    ."Outro nome;Empresa A;;;INES@example.com;;;\r\n"
    ."João Reis;Empresa B;;;;220000001;;\r\n";
$import = crm_test_contacts_csv($csv);
try {
    $service->importContacts($import);
    throw new RuntimeException('Um utilizador de consulta conseguiu importar contactos.');
} catch (InvalidArgumentException $expected) {
}
$pdo->exec("INSERT INTO erp_user_permissions(user_id,permission_code,is_allowed) VALUES(1,'crm.manage',1),(2,'crm.view',1)");

try {
    crm_test_contacts_csv($csv."Inválido;;;;sem-email;;;\r\n");
    throw new RuntimeException('O importador aceitou um endereço inválido.');
} catch (InvalidArgumentException $expected) {
    if (strpos($expected->getMessage(), 'Registo 5') === false) throw $expected;
}
if ($service->importContacts($import) !== ['imported'=>2, 'duplicates'=>1]) {
    throw new RuntimeException('A importação de contactos ou a deteção de duplicados falhou.');
}
if ($service->importContacts($import) !== ['imported'=>0, 'duplicates'=>3]) {
    throw new RuntimeException('A repetição da importação duplicou contactos.');
}
$pdo->exec("INSERT INTO crm_contacts(name,lead_id) VALUES('Contacto privado', ".(int)$private.")");
$bruno = new CrmService($pdo, ['id'=>2,'is_admin'=>0,'access_profile'=>'Comercial']);
if (count($bruno->contacts('', 1)) !== 2 || count($service->contacts('', 1)) !== 3) {
    throw new RuntimeException('A partilha de contactos comerciais ou a privacidade de leads falhou.');
}
$found = $bruno->contacts('Empresa A', 1);
if (count($found) !== 1 || $found[0]['name'] !== 'Inês Silva' || $found[0]['notes'] !== "Nota; comercial\r\nSegunda linha") {
    throw new RuntimeException('A leitura do modelo ou a pesquisa de contactos falhou.');
}
echo "OK CRM: importação, duplicados, pesquisa e permissões de contactos\n";

$international = crm_test_contacts_csv(
    implode(';', CrmContactImport::HEADERS)."\n"
    ."Equipa Porto;Grupo Internacional;;;sales@example.com;;;;Embalagens;Portugal\n"
    ."Equipa Paris;Grupo Internacional;;;sales@example.com;;;;Embalagens;França\n"
    ."Equipa Paris;Grupo Internacional;;;SALES@example.com;;;;Embalagens;frança\n"
);
if ($service->importContacts($international) !== ['imported'=>2, 'duplicates'=>1]) {
    throw new RuntimeException('Contactos com o mesmo email em países diferentes devem ser preservados.');
}
$found = $bruno->contacts('grupo', 1, 'embalagens', 'frança');
if (count($found) !== 1 || $found[0]['name'] !== 'Equipa Paris'
    || $found[0]['sector'] !== 'Embalagens' || $found[0]['company_country'] !== 'França'
    || count($bruno->contacts('', 1, 'metalurgia', 'frança')) !== 0) {
    throw new RuntimeException('Os filtros de setor e país não funcionam em conjunto.');
}
$pdo->exec("INSERT INTO erp_customers(id,name,country) VALUES(20,'Cliente ERP','Espanha')");
$pdo->exec("INSERT INTO crm_contacts(name,customer_id) VALUES('Contacto ERP',20)");
$erpContacts = $bruno->contacts('', 1, '', 'espanha');
if (count($erpContacts) !== 1 || $erpContacts[0]['company_country'] !== 'Espanha') {
    throw new RuntimeException('O país do cliente ERP associado não está disponível.');
}
echo "OK CRM: modelo anterior, setor, país, filiais e filtros combinados\n";

$prospecting = crm_test_contacts_csv(
    implode(';', array_keys(CrmContactImport::TEMPLATE_COLUMNS))."\n"
    ."Empresa Modelo;Contacto Modelo;Direção;;+351 210 000 000;modelo@example.com;Rua do Cartão;Portugal;Observação\n"
    .";;;;;email-isolado@example.com;;;\n"
    ."Empresa Modelo;Contacto sem canais;;;;;;;\n"
);
if ($service->importContacts($prospecting) !== ['imported' => 3, 'duplicates' => 0]
    || $service->importContacts($prospecting) !== ['imported' => 0, 'duplicates' => 3]) {
    throw new RuntimeException('O modelo de prospeção deve aceitar contactos incompletos e evitar duplicados.');
}
$card = $service->contacts('modelo@example.com', 1)[0];
if ($card['card_address'] !== 'Rua do Cartão' || $card['job_title'] !== 'Direção' || $card['notes'] !== 'Observação') {
    throw new RuntimeException('Os campos do cartão devem ser preservados.');
}
echo "OK CRM: modelo de prospeção e morada do cartão\n";
