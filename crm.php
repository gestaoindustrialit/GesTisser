<?php
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/erp_migrations.php';
require_once __DIR__.'/crm_migrations.php';
require_once __DIR__.'/app/Services/CrmService.php';
require_login();
gt_erp_run_phase1_migrations($pdo); crm_run_migrations($pdo);
$user=current_user($pdo)?:[];$crm=new CrmService($pdo,$user);
if((int)($user['crm_enabled']??1)!==1||(int)($user['pin_only_login']??0)===1||!$crm->canView()){http_response_code(403);exit('O módulo de CRM não está ativo para este utilizador.');}
$view = is_string($_GET['view'] ?? null) ? $_GET['view'] : 'dashboard';
$notice = $_SESSION['crm_notice'] ?? '';
unset($_SESSION['crm_notice']);
$error = '';
$requestMethod = $_SERVER['REQUEST_METHOD'];
$isCatalog = in_array($view, ['contacts', 'customers', 'leads'], true);
$filters = [];
foreach (array_merge(['q', 'country'], array_keys(CrmCommercialProfile::FIELDS)) as $field) {
    if (isset($_GET[$field]) && is_string($_GET[$field]) && trim($_GET[$field]) !== '') {
        $filters[$field] = trim($_GET[$field]);
    }
}
$canManage = $crm->canManage();
if ($isCatalog && $requestMethod === 'GET' && in_array($_GET['download'] ?? '', ['template', 'export'], true)) {
    require_once __DIR__.'/app/Services/CrmContactImport.php';
    $export = $_GET['download'] === 'export';
    if (!$export && !$canManage) {
        http_response_code(403);
        exit('Não tem permissão para gerir o CRM.');
    }
    $filename = ['contacts'=>'contactos', 'customers'=>'empresas', 'leads'=>'leads'][$view];
    CrmContactImport::sendCsv(($export ? 'crm_' : 'modelo_crm_').$filename.'.csv', CrmContactImport::template($view),
        $export ? $crm->commercialExport($view, $filters) : []);
    exit;
}

if ($requestMethod === 'POST' && validate_csrf_or_abort(false)) {
    $action = $_POST['action'] ?? '';
    try {
        $recordId = (int)($_POST['record_id'] ?? 0);
        if ($action === 'save_lead') {
            $id = $crm->saveLead($_POST, $recordId);
            $_SESSION['crm_notice'] = 'Lead guardado.';
            header('Location: crm.php?view=lead&id='.$id, true, 303);
            exit;
        }
        if ($action === 'save_company' || $action === 'save_contact') {
            $companyAction = $action === 'save_company';
            $id = $companyAction ? $crm->saveCompany($_POST, $recordId) : $crm->saveContact($_POST, $recordId);
            $_SESSION['crm_notice'] = $companyAction ? 'Empresa guardada.' : 'Contacto guardado.';
            header('Location: crm.php?view='.($companyAction ? 'company' : 'contact').'&id='.$id, true, 303);
            exit;
        }
        if (in_array($action, ['import_contacts', 'import_catalog'], true) && $isCatalog) {
            if (!$canManage) {
                http_response_code(403);
                exit('Não tem permissão para gerir o CRM.');
            }
            require_once __DIR__.'/app/Services/CrmContactImport.php';
            $file = $_FILES['contacts_file'] ?? [];
            $extension = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
            $extensions = $view === 'contacts' ? ['csv', 'xlsx'] : ['csv'];
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $file['size'] > CrmContactImport::MAX_BYTES
                || !in_array($extension, $extensions, true) || !is_uploaded_file($file['tmp_name'])) {
                throw new InvalidArgumentException($view === 'contacts'
                    ? 'Selecione um ficheiro Excel (.xlsx) ou CSV até 1 MB.' : 'Selecione um ficheiro CSV até 1 MB.');
            }
            $result = $crm->importCommercialRecords($view, CrmContactImport::read($file['tmp_name'], $extension, $view));
            $_SESSION['crm_notice'] = $view === 'contacts'
                ? sprintf('Contactos importados: %d. Duplicados ignorados: %d.', $result['imported'], $result['duplicates'])
                : ($view === 'leads'
                    ? sprintf('Leads criados: %d. Leads existentes reconhecidos: %d.', $result['imported'], $result['duplicates'])
                    : sprintf('Empresas processadas: %d.', $result['imported']));
            header('Location: crm.php?view='.$view, true, 303);
            exit;
        }
        if ($action === 'save_activity') {
            $crm->saveActivity($_POST + (isset($_POST['lead_id']) ? [] : ['activity_target'=>'']));
            $_SESSION['crm_notice'] = 'Atividade criada.';
            header('Location: crm.php?'.http_build_query(['view'=>$view] + $filters + array_intersect_key($_GET, ['id'=>true, 'page'=>true])), true, 303);
            exit;
        }
        if ($action === 'complete_activity') {
            $pdo->prepare('UPDATE crm_activities SET status="COMPLETED",completed_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP
                WHERE id=? AND (assigned_to=? OR ?=1)')->execute([(int)$_POST['id'], (int)$user['id'], $crm->isAdmin() ? 1 : 0]);
            $notice = 'Atividade concluída.';
        }
        if ($action === 'move_opportunity') {
            $crm->moveOpportunity((int)$_POST['id'], (string)$_POST['stage']);
            if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
                header('Content-Type: application/json');
                echo json_encode(['ok'=>true]);
                exit;
            }
            $notice = 'Pipeline atualizado.';
        }
    } catch (Throwable $exception) {
        if ($exception instanceof InvalidArgumentException || $action === 'move_opportunity') {
            $error = $exception->getMessage();
        } else {
            error_log('CRM write: '.$exception->getMessage());
            $error = 'Não foi possível concluir a operação. Tente novamente.';
        }
        if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(['ok'=>false, 'error'=>$error]);
            exit;
        }
    }
}

$id = max(0, (int)($_GET['id'] ?? 0));
$companyOptions = $crm->companies();
$detail = null;
if ($view === 'contacts') {
    $contactPage = max(1, min(1000000, (int)($_GET['page'] ?? 1)));
    $contacts = $crm->contacts($filters['q'] ?? '', $contactPage, $filters['sector'] ?? '', $filters['country'] ?? '', $filters);
} elseif ($view === 'lead') {
    $detail = $id ? ($crm->leads([], $id)[0] ?? null) : null;
} elseif ($view === 'company') {
    $detail = $id ? ($crm->companies([], $id)[0] ?? null) : null;
} elseif ($view === 'contact') {
    $detail = $id ? ($crm->contacts('', 0, '', '', [], $id)[0] ?? null) : null;
    if (!$id && $canManage) {
        $detail = ['company_id'=>(int)($_GET['company_id'] ?? 0)];
    }
} elseif ($view === 'customer' && $id) {
    $lookup = $pdo->prepare('SELECT * FROM erp_customers WHERE id = ?');
    $lookup->execute([$id]);
    $erpCompany = $lookup->fetch(PDO::FETCH_ASSOC);
    if ($erpCompany) {
        $nameKey = CrmCommercialProfile::identity($erpCompany['name']);
        $countryKey = CrmCommercialProfile::identity((string)$erpCompany['country']);
        foreach ($companyOptions as $company) {
            if ((int)$company['erp_customer_id'] === $id) {
                header('Location: crm.php?view=company&id='.$company['id']);
                exit;
            }
            if ($company['name_key'] === $nameKey && $company['country_key'] === $countryKey && !$company['erp_customer_id']) {
                $detail = $company + ['locality'=>$erpCompany['city']];
            }
        }
        $detail = $detail ?? ['name'=>$erpCompany['name'], 'country'=>$erpCompany['country'], 'locality'=>$erpCompany['city']];
        $detail['erp_customer_id'] = $id;
    }
}
if (($view === 'lead' && $detail === null) || (in_array($view, ['company', 'contact', 'customer'], true)
    && $detail === null && ($id || !$canManage || $view === 'customer'))) {
    http_response_code(404);
} elseif ($view === 'company' && !$id) {
    $detail = [];
}
$activityLeads = $crm->leads();
$dashboard=$crm->dashboard();$leads=$view === 'leads' ? ($filters ? $crm->leads($filters) : $activityLeads) : [];$activities=$crm->activities();
$opportunities=$pdo->query('SELECT o.*,COALESCE(c.name,o.company) company_name,u.name assigned_name,(SELECT MIN(due_datetime) FROM crm_activities a WHERE a.related_type="opportunity" AND a.related_id=o.id AND a.status="PENDING") next_activity FROM crm_opportunities o LEFT JOIN erp_customers c ON c.id=o.customer_id LEFT JOIN users u ON u.id=o.assigned_to ORDER BY o.updated_at DESC')->fetchAll();
$customers = [];
if ($view === 'customers') {
    $allowedErpCustomers = array_column($crm->erpCompaniesWithoutProfile($filters), 'id');
    $allowedErpCustomers = array_fill_keys($allowedErpCustomers, true);
    $erpRows = $pdo->query('SELECT c.*,COUNT(DISTINCT po.id) order_count,MAX(po.created_at) last_order,
        COALESCE(SUM(po.planned_quantity*COALESCE(fp.sale_price,0)),0) commercial_value
        FROM erp_customers c LEFT JOIN erp_production_orders po ON po.customer_id=c.id
        LEFT JOIN erp_finished_products fp ON fp.id=po.finished_product_id GROUP BY c.id ORDER BY c.name')->fetchAll();
    foreach ($erpRows as $erpRow) {
        if (isset($allowedErpCustomers[$erpRow['id']])) {
            $customers[] = $erpRow;
        }
    }
}
$pageTitle='CRM · '.(['dashboard'=>'Dashboard','day'=>'Meu Dia','leads'=>'Leads','pipeline'=>'Pipeline','customers'=>'Clientes 360º','customer'=>'Ficha de empresa','company'=>'Ficha de empresa','lead'=>'Ficha de lead','contact'=>'Ficha de contacto','contacts'=>'Contactos','projects'=>'Projetos','activities'=>'Atividades','agenda'=>'Agenda','tasks'=>'Tarefas','reports'=>'Relatórios','settings'=>'Configurações'][$view]??'Comercial');$bodyClass='bg-light crm-page';require __DIR__.'/partials/header.php';
$money=function($v){return number_format((float)$v,0,',','.').' €';};
?>
<link href="assets/crm.css?v=<?=h((string)(@filemtime(__DIR__.'/assets/crm.css')?:'1'))?>" rel="stylesheet">
<div class="crm-shell">
<?php if($notice):?><div class="alert alert-success"><?=h($notice)?></div><?php endif;if($error):?><div class="alert alert-danger"><?=h($error)?></div><?php endif;?>
<header class="crm-hero"><div><span class="crm-eyebrow"><i class="bi bi-stars"></i> Centro comercial</span><h2><?=h(str_replace('CRM · ','',$pageTitle))?></h2><p>Relações, vendas e dados reais do ERP num único espaço.</p></div><div class="crm-hero-actions"><button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#activityModal"><i class="bi bi-plus-circle"></i> Atividade</button><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#leadModal"><i class="bi bi-person-plus"></i> Novo lead</button></div></header>
<?php if($view==='dashboard'): $d=$dashboard;?>
<section class="crm-kpis">
<?php foreach([
 ['Leads ativos',$d['leads']['active'],'bi-person-lines-fill','leads'],['Novos este mês',$d['leads']['new_month'],'bi-sparkles','leads&filter=new'],['Oportunidades abertas',$d['opportunities']['open_count'],'bi-bullseye','pipeline'],['Pipeline total',$money($d['opportunities']['pipeline']),'bi-bar-chart-steps','pipeline'],['Pipeline ponderado',$money($d['opportunities']['weighted']),'bi-graph-up-arrow','pipeline'],['Negócios ganhos',$d['opportunities']['won'],'bi-trophy','pipeline&filter=won'],['Negócios perdidos',$d['opportunities']['lost'],'bi-x-circle','pipeline&filter=lost'],['Taxa conversão',(($d['opportunities']['won']+$d['opportunities']['lost'])?number_format($d['opportunities']['won']*100/($d['opportunities']['won']+$d['opportunities']['lost']),1,',','.'):0).'%','bi-percent','reports'],['Tarefas pendentes',$d['activities']['pending'],'bi-check2-square','tasks'],['Atividades atrasadas',$d['activities']['overdue'],'bi-alarm','day'],['Clientes ativos',$d['customers'],'bi-buildings','customers'],['Leads esquecidos',$d['leads']['stale'],'bi-exclamation-triangle','leads&filter=stale']
 ] as $k):?><a class="crm-kpi" href="crm.php?view=<?=$k[3]?>"><i class="bi <?=$k[2]?>"></i><strong><?=$k[1]?></strong><b><?=h((string)$k[0])?></b><span>Explorar <i class="bi bi-arrow-right"></i></span></a><?php endforeach;?>
</section>
<div class="crm-grid"><section class="crm-panel"><header><div><small>AGENDA COMERCIAL</small><h3>O que precisa da sua atenção</h3></div><a href="crm.php?view=day">Ver Meu Dia</a></header><?php foreach(array_slice($activities,0,6) as $a):?><div class="crm-agenda-row <?=empty($a['completed_at'])&&$a['due_datetime']<date('Y-m-d H:i:s')?'is-overdue':''?>"><time><?=h($a['due_datetime']?date('H:i',strtotime($a['due_datetime'])):'—')?></time><i class="bi bi-<?=($a['type']==='CALL'?'telephone':($a['type']==='MEETING'?'people':'check2-circle'))?>"></i><div><strong><?=h($a['title'])?></strong><small><?=h($a['type'])?> · <?=h((string)$a['due_datetime'])?></small></div></div><?php endforeach;if(!$activities):?><div class="crm-empty">Sem atividades. Crie o primeiro contacto comercial.</div><?php endif;?></section><section class="crm-panel"><header><div><small>FORECAST</small><h3>Previsão ponderada</h3></div></header><div class="crm-forecast"><div><span>Este mês</span><b><?=$money($d['opportunities']['weighted'])?></b></div><div class="crm-donut" style="--value:<?=min(100,(int)($d['opportunities']['pipeline']?($d['opportunities']['weighted']/$d['opportunities']['pipeline']*100):0))?>"><span><?=($d['opportunities']['pipeline']?round($d['opportunities']['weighted']/$d['opportunities']['pipeline']*100):0)?>%</span></div></div><p class="text-muted small">Calculado de forma transparente: valor estimado × probabilidade.</p></section></div>
<?php elseif(in_array($view,['day','activities','agenda','tasks'],true)):?>
<section class="crm-panel"><header><div><small>ATRASADO · HOJE · PRÓXIMOS</small><h3>Meu Dia</h3></div><button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#activityModal">Nova atividade</button></header><?php $last='';foreach($activities as $a):$ts=$a['due_datetime']?strtotime($a['due_datetime']):null;$group=$a['completed_at']?'CONCLUÍDO':(!$ts?'SEM DATA':($ts<time()?'ATRASADO':(date('Y-m-d',$ts)===date('Y-m-d')?'HOJE':(date('Y-m-d',$ts)===date('Y-m-d',strtotime('+1 day'))?'AMANHÃ':'ESTA SEMANA'))));if($group!==$last):?><h4 class="crm-group-title"><?=h($group)?></h4><?php $last=$group;endif;?><article class="crm-task"><time><?=h($ts?date('d/m H:i',$ts):'—')?></time><span class="crm-type"><?=h($a['type'])?></span><div><strong><?=h($a['title'])?></strong><p><?=h((string)$a['description'])?></p><?php if ($a['lead_company'] !== null): ?><a href="crm.php?view=lead&amp;id=<?=(int)$a['related_id']?>"><?=h($a['lead_company'])?></a><?php elseif ($a['contact_name'] !== null): ?><a href="crm.php?view=contact&amp;id=<?=(int)$a['related_id']?>"><?=h($a['contact_name'])?></a><?php endif; ?></div><?php if(!$a['completed_at']):?><form method="post"><?=csrf_input()?><input type="hidden" name="action" value="complete_activity"><input type="hidden" name="id" value="<?=$a['id']?>"><button class="btn btn-sm btn-outline-success"><i class="bi bi-check2"></i> Concluir</button></form><?php endif;?></article><?php endforeach;?></section>
<?php elseif($view==='leads'): require __DIR__.'/partials/crm_leads.php'; ?>
<?php elseif(in_array($view, ['lead', 'company', 'customer', 'contact'], true)): require __DIR__.'/partials/crm_record.php'; ?>
<?php elseif($view==='pipeline'):?>
<div class="crm-kanban" data-crm-kanban><?php foreach(['NEW'=>'Novo','CONTACTED'=>'Contactado','QUALIFIED'=>'Qualificado','PROPOSAL'=>'Proposta','NEGOTIATION'=>'Negociação','WON'=>'Ganho','LOST'=>'Perdido'] as $stage=>$label):?><section class="crm-column" data-stage="<?=$stage?>"><header><span><?=$label?></span><b><?=count(array_filter($opportunities,function($o)use($stage){return $o['stage']===$stage;}))?></b></header><div class="crm-dropzone"><?php foreach($opportunities as $o):if($o['stage']!==$stage)continue;?><article class="crm-deal" draggable="true" data-id="<?=$o['id']?>"><small><?=h($o['company_name'])?></small><h4><?=h($o['title'])?></h4><strong><?=$money($o['estimated_value'])?></strong><div class="progress"><span style="width:<?=$o['probability']?>%"></span></div><footer><span><?=$o['probability']?>%</span><span><i class="bi bi-person"></i> <?=h($o['assigned_name'])?></span></footer></article><?php endforeach;?></div></section><?php endforeach;?></div>
<?php elseif($view==='customers'):?>
<?php require __DIR__.'/partials/crm_companies.php'; ?>
<section class="crm-panel"><header><div><small>ERP + CRM</small><h3>Clientes 360º</h3></div></header><div class="crm-customer-grid"><?php foreach($customers as $c):?><a class="crm-customer" href="crm.php?view=customer&id=<?=$c['id']?>"><span class="crm-avatar"><?=h(strtoupper(substr($c['name'],0,2)))?></span><div><h4><?=h($c['name'])?></h4><p><?=h($c['city'].' · '.$c['tax_number'])?></p><div><span><b><?=$money($c['commercial_value'])?></b> volume ERP</span><span><b><?=$c['order_count']?></b> encomendas</span><span><b><?=h($c['last_order']?date('d/m/Y',strtotime($c['last_order'])):'—')?></b> última compra</span></div></div><i class="bi bi-chevron-right"></i></a><?php endforeach;?></div></section>
<?php elseif($view==='contacts'): require __DIR__.'/partials/crm_contacts.php'; ?>
<?php else:?>
<section class="crm-panel crm-empty-state"><i class="bi bi-cone-striped"></i><h3><?=h(str_replace('CRM · ','',$pageTitle))?></h3><p>Esta área partilha o modelo central do CRM e está pronta para evolução sem duplicar dados do ERP.</p><a class="btn btn-primary" href="crm.php">Voltar ao dashboard</a></section>
<?php endif;?>
</div>
<div class="modal fade" id="leadModal" tabindex="-1" aria-labelledby="crm-lead-modal-title">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form method="post" action="crm.php?view=leads" class="modal-content">
            <?=csrf_input()?><input type="hidden" name="action" value="save_lead">
            <div class="modal-header"><h2 class="modal-title fs-5" id="crm-lead-modal-title">Novo lead</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
            <div class="modal-body">
                <?php $formType = 'lead'; $formRecord = $error !== '' && ($_POST['action'] ?? '') === 'save_lead' && empty($_POST['record_id']) ? array_filter($_POST, 'is_string') : []; require __DIR__.'/partials/crm_record_fields.php'; ?>
            </div>
            <div class="modal-footer"><button class="btn btn-primary">Criar lead</button></div>
        </form>
    </div>
</div>
<?php
$activityInput = $error !== '' && ($_POST['action'] ?? '') === 'save_activity' ? array_filter($_POST, 'is_string') : [];
$selectedActivityTarget = $activityInput['activity_target'] ?? (
    in_array($view, ['lead', 'contact'], true) && isset($detail['id']) ? $view.':'.$detail['id'] : ''
);
?>
<div class="modal fade" id="activityModal" tabindex="-1" aria-labelledby="crm-activity-title">
    <div class="modal-dialog modal-dialog-scrollable">
        <form method="post" class="modal-content">
            <?=csrf_input()?><input type="hidden" name="action" value="save_activity">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="crm-activity-title">Nova atividade</h2>
                <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body row g-3">
                <?php if ($activityInput): ?><div class="alert alert-danger" role="alert"><?=h($error)?></div><?php endif; ?>
                <label class="form-label">Tipo
                    <select class="form-select" name="type">
                        <?php foreach (['CALL','EMAIL','MEETING','TASK','FOLLOW_UP','QUOTE','NOTE','OTHER'] as $type): ?>
                            <option <?=($activityInput['type'] ?? '') === $type ? 'selected' : ''?>><?=h($type)?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="form-label">Título<input class="form-control" name="title" value="<?=h($activityInput['title'] ?? '')?>" required></label>
                <div>
                    <label class="form-label" for="crm-activity-lead">Lead ou contacto <span class="text-muted">(opcional)</span></label>
                    <select class="form-select" id="crm-activity-lead" name="activity_target" data-search-placeholder="Pesquisar empresa, nome ou email…">
                        <option value="">Sem associação</option>
                        <?php foreach ($activityLeads as $activityLead): ?>
                            <?php $leadMeta = implode(' · ', array_filter([$activityLead['contact_name'], $activityLead['email']])); ?>
                            <option value="lead:<?=(int)$activityLead['id']?>" data-title="<?=h($activityLead['company'])?>" data-meta="<?=h($leadMeta ? 'Lead · '.$leadMeta : 'Lead')?>"
                                <?=$selectedActivityTarget === 'lead:'.$activityLead['id'] ? 'selected' : ''?>><?=h(implode(' · ', array_filter([$activityLead['company'], 'Lead', $leadMeta])))?></option>
                        <?php endforeach; ?>
                        <?php foreach ($crm->contacts('', 0) as $activityContact): ?>
                            <?php
                            $contactTitle = $activityContact['name'] ?: ($activityContact['company_name']
                                ?: ($activityContact['email'] ?: ($activityContact['mobile'] ?: $activityContact['phone'])));
                            $contactMeta = implode(' · ', array_filter(['Contacto',
                                $activityContact['company_name'] === $contactTitle ? '' : $activityContact['company_name'],
                                $activityContact['email'] === $contactTitle ? '' : $activityContact['email'],
                            ]));
                            ?>
                            <option value="contact:<?=(int)$activityContact['id']?>" data-title="<?=h($contactTitle)?>" data-meta="<?=h($contactMeta)?>"
                                <?=$selectedActivityTarget === 'contact:'.$activityContact['id'] ? 'selected' : ''?>><?=h(implode(' · ', array_filter([$contactTitle, $contactMeta])))?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <label class="form-label">Descrição<textarea class="form-control" name="description"><?=h($activityInput['description'] ?? '')?></textarea></label>
                <label class="form-label">Prazo<input class="form-control" type="datetime-local" name="due_datetime" value="<?=h($activityInput['due_datetime'] ?? '')?>"></label>
                <label class="form-label">Prioridade
                    <select class="form-select" name="priority">
                        <?php foreach (['LOW','MEDIUM','HIGH'] as $priority): ?>
                            <option <?=($activityInput['priority'] ?? 'MEDIUM') === $priority ? 'selected' : ''?>><?=h($priority)?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <div class="modal-footer"><button class="btn btn-primary">Guardar</button></div>
        </form>
    </div>
</div>
<?php if ($error !== '' && ($_POST['action'] ?? '') === 'save_lead' && empty($_POST['record_id'])): ?>
<script>window.addEventListener('load', function () { if (window.bootstrap) bootstrap.Modal.getOrCreateInstance(document.getElementById('leadModal')).show(); });</script>
<?php endif; ?>
<script src="assets/crm.js?v=<?=h((string)(@filemtime(__DIR__.'/assets/crm.js')?:'1'))?>"></script>
<?php require __DIR__.'/partials/footer.php';?>
