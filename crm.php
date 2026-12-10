<?php
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/erp_migrations.php';
require_once __DIR__.'/crm_migrations.php';
require_once __DIR__.'/app/Services/CrmService.php';
require_login();
gt_erp_run_phase1_migrations($pdo); crm_run_migrations($pdo);
$user=current_user($pdo)?:[];$crm=new CrmService($pdo,$user);
if((int)($user['crm_enabled']??1)!==1||(int)($user['pin_only_login']??0)===1||!$crm->canView()){http_response_code(403);exit('O módulo de CRM não está ativo para este utilizador.');}
$view = (string)($_GET['view'] ?? 'dashboard');
$filter = (string)($_GET['filter'] ?? '');
if ($view === 'tasks' || $view === 'activities') {
    $filter = $view === 'tasks' ? 'tasks' : $filter;
    $view = 'agenda';
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        header('Location: crm.php?view=agenda'.($filter === 'tasks' ? '&filter=tasks' : ''));
        exit;
    }
}
if ($view === 'customers' || $view === 'customer' || $view === 'projects') {
    header('Location: crm.php');
    exit;
}
$notice = $_SESSION['crm_activity_notice'] ?? '';
unset($_SESSION['crm_activity_notice']);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && validate_csrf_or_abort(false)) {
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'save_lead') {
            $id = $crm->saveLead($_POST);
            header('Location: crm.php?view=leads&created='.$id);
            exit;
        }
        if (in_array($action, ['save_activity', 'edit_activity', 'complete_activity'], true)) {
            $id = (int)($_POST['id'] ?? 0);
            if ($action === 'complete_activity') {
                $crm->completeActivity($id);
                $notice = 'Atividade concluída.';
            } else {
                // Activity assignment and links are managed separately from the agenda form.
                $data = array_intersect_key($_POST, array_flip(['type', 'title', 'description', 'due_datetime', 'priority']));
                if ($action === 'edit_activity') {
                    $crm->editActivity($id, $data);
                    $notice = 'Atividade atualizada.';
                } else {
                    $crm->saveActivity($crm->agendaActivityData($data));
                    $notice = 'Atividade criada.';
                }
            }
            $_SESSION['crm_activity_notice'] = $notice;
            $target = $view === 'day' ? 'day' : 'agenda';
            header('Location: crm.php?'.http_build_query(['view'=>$target, 'filter'=>$filter]), true, 303);
            exit;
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
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(['ok'=>false,'error'=>$error]);
            exit;
        }
    }
}
$dashboard = $view === 'dashboard' ? $crm->dashboard() : [];
$leads = $view === 'leads' ? $crm->leads() : [];
$activities = in_array($view, ['dashboard', 'day', 'agenda'], true) ? $crm->activities() : [];
if ($view === 'pipeline') {
    $opportunities = $pdo->query('SELECT o.*,COALESCE(c.name,o.company) company_name,u.name assigned_name FROM crm_opportunities o LEFT JOIN erp_customers c ON c.id=o.customer_id LEFT JOIN users u ON u.id=o.assigned_to ORDER BY o.updated_at DESC')->fetchAll();
}
$activityTypes = CrmService::ACTIVITY_TYPES;
$pageTitle='CRM · '.(['dashboard'=>'Dashboard','day'=>'Meu Dia','leads'=>'Leads','pipeline'=>'Pipeline','contacts'=>'Contactos','agenda'=>'Agenda','reports'=>'Relatórios','settings'=>'Configurações'][$view]??'Comercial');$bodyClass='bg-light crm-page';require __DIR__.'/partials/header.php';
$money=function($v){return number_format((float)$v,0,',','.').' €';};
?>
<link href="assets/crm.css?v=<?=h((string)(@filemtime(__DIR__.'/assets/crm.css')?:'1'))?>" rel="stylesheet">
<div class="crm-shell">
<?php if($notice):?><div class="alert alert-success"><?=h($notice)?></div><?php endif;if($error):?><div class="alert alert-danger"><?=h($error)?></div><?php endif;?>
<header class="crm-hero"><div><span class="crm-eyebrow"><i class="bi bi-stars"></i> Centro comercial</span><h2><?=h(str_replace('CRM · ','',$pageTitle))?></h2><p>Relações, vendas e dados reais do ERP num único espaço.</p></div><div class="crm-hero-actions"><button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#activityModal"><i class="bi bi-plus-circle"></i> Atividade</button><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#leadModal"><i class="bi bi-person-plus"></i> Novo lead</button></div></header>
<?php if($view==='dashboard'): $d=$dashboard;?>
<section class="crm-kpis">
<?php foreach([
 ['Leads ativos',$d['leads']['active'],'bi-person-lines-fill','leads'],['Novos este mês',$d['leads']['new_month'],'bi-sparkles','leads&filter=new'],['Oportunidades abertas',$d['opportunities']['open_count'],'bi-bullseye','pipeline'],['Pipeline total',$money($d['opportunities']['pipeline']),'bi-bar-chart-steps','pipeline'],['Pipeline ponderado',$money($d['opportunities']['weighted']),'bi-graph-up-arrow','pipeline'],['Negócios ganhos',$d['opportunities']['won'],'bi-trophy','pipeline&filter=won'],['Negócios perdidos',$d['opportunities']['lost'],'bi-x-circle','pipeline&filter=lost'],['Taxa conversão',(($d['opportunities']['won']+$d['opportunities']['lost'])?number_format($d['opportunities']['won']*100/($d['opportunities']['won']+$d['opportunities']['lost']),1,',','.'):0).'%','bi-percent','reports'],['Tarefas pendentes',$d['activities']['pending_tasks'],'bi-check2-square','agenda&filter=tasks'],['Atividades atrasadas',$d['activities']['overdue'],'bi-alarm','agenda&filter=overdue'],['Leads esquecidos',$d['leads']['stale'],'bi-exclamation-triangle','leads&filter=stale']
 ] as $k):?><a class="crm-kpi" href="crm.php?view=<?=h($k[3])?>"><i class="bi <?=$k[2]?>"></i><strong><?=$k[1]?></strong><b><?=h((string)$k[0])?></b><span>Explorar <i class="bi bi-arrow-right"></i></span></a><?php endforeach;?>
</section>
<div class="crm-grid"><section class="crm-panel"><header><div><small>AGENDA COMERCIAL</small><h3>O que precisa da sua atenção</h3></div><a href="crm.php?view=day">Ver Meu Dia</a></header><?php foreach(array_slice($activities,0,6) as $a):?><div class="crm-agenda-row <?=empty($a['completed_at'])&&$a['due_datetime']<date('Y-m-d H:i:s')?'is-overdue':''?>"><time><?=h($a['due_datetime']?date('H:i',strtotime($a['due_datetime'])):'—')?></time><i class="bi bi-<?=($a['type']==='CALL'?'telephone':($a['type']==='MEETING'?'people':'check2-circle'))?>"></i><div><strong><?=h($a['title'])?></strong><small><?=h($a['type'])?> · <?=h((string)$a['due_datetime'])?></small></div></div><?php endforeach;if(!$activities):?><div class="crm-empty">Sem atividades. Crie o primeiro contacto comercial.</div><?php endif;?></section><section class="crm-panel"><header><div><small>FORECAST</small><h3>Previsão ponderada</h3></div></header><div class="crm-forecast"><div><span>Este mês</span><b><?=$money($d['opportunities']['weighted'])?></b></div><div class="crm-donut" style="--value:<?=min(100,(int)($d['opportunities']['pipeline']?($d['opportunities']['weighted']/$d['opportunities']['pipeline']*100):0))?>"><span><?=($d['opportunities']['pipeline']?round($d['opportunities']['weighted']/$d['opportunities']['pipeline']*100):0)?>%</span></div></div><p class="text-muted small">Calculado de forma transparente: valor estimado × probabilidade.</p></section></div>
<?php elseif ($view === 'day' || $view === 'agenda'): ?>
<?php require __DIR__.'/partials/crm_agenda.php'; ?>
<?php elseif($view==='leads'):?>
<section class="crm-panel"><header><div><small>PROSPEÇÃO</small><h3><?=count($leads)?> leads acessíveis</h3></div><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#leadModal">Novo lead</button></header><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Empresa / contacto</th><th>Estado</th><th>Prioridade</th><th>Potencial</th><th>Responsável</th><th>Última interação</th></tr></thead><tbody><?php foreach($leads as $l):?><tr><td><strong><?=h($l['company'])?></strong><small class="d-block text-muted"><?=h($l['contact_name'].' · '.$l['email'])?></small></td><td><span class="crm-pill"><?=h($l['status'])?></span></td><td><?=h($l['priority'])?></td><td><?=$money($l['estimated_value'])?> · <?=$l['probability']?>%</td><td><?=h($l['assigned_name'])?></td><td><?=h((string)($l['last_activity_at']?:$l['created_at']))?></td></tr><?php endforeach;?></tbody></table></div></section>
<?php elseif($view==='pipeline'):?>
<div class="crm-kanban" data-crm-kanban><?php foreach(['NEW'=>'Novo','CONTACTED'=>'Contactado','QUALIFIED'=>'Qualificado','PROPOSAL'=>'Proposta','NEGOTIATION'=>'Negociação','WON'=>'Ganho','LOST'=>'Perdido'] as $stage=>$label):?><section class="crm-column" data-stage="<?=$stage?>"><header><span><?=$label?></span><b><?=count(array_filter($opportunities,function($o)use($stage){return $o['stage']===$stage;}))?></b></header><div class="crm-dropzone"><?php foreach($opportunities as $o):if($o['stage']!==$stage)continue;?><article class="crm-deal" draggable="true" data-id="<?=$o['id']?>"><small><?=h($o['company_name'])?></small><h4><?=h($o['title'])?></h4><strong><?=$money($o['estimated_value'])?></strong><div class="progress"><span style="width:<?=$o['probability']?>%"></span></div><footer><span><?=$o['probability']?>%</span><span><i class="bi bi-person"></i> <?=h($o['assigned_name'])?></span></footer></article><?php endforeach;?></div></section><?php endforeach;?></div>
<?php else:?>
<section class="crm-panel crm-empty-state"><i class="bi bi-cone-striped"></i><h3><?=h(str_replace('CRM · ','',$pageTitle))?></h3><p>Esta área partilha o modelo central do CRM e está pronta para evolução sem duplicar dados do ERP.</p><a class="btn btn-primary" href="crm.php">Voltar ao dashboard</a></section>
<?php endif;?>
</div>
<div class="modal fade" id="leadModal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-scrollable"><form method="post" class="modal-content"><?=csrf_input()?><input type="hidden" name="action" value="save_lead"><div class="modal-header"><div><small class="text-primary fw-bold">PROSPEÇÃO</small><h2 class="modal-title fs-5">Novo lead</h2></div><button class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><div class="row g-3"><?php foreach(['company'=>'Empresa *','contact_name'=>'Contacto','email'=>'Email','phone'=>'Telefone','mobile'=>'Telemóvel','website'=>'Website','tax_number'=>'NIF','country'=>'País','district'=>'Distrito','locality'=>'Localidade','source'=>'Origem','segment'=>'Segmento','potential'=>'Potencial'] as $n=>$l):?><label class="col-md-6 form-label"><?=$l?><input class="form-control mt-1" name="<?=$n?>" <?=$n==='company'?'required':''?>></label><?php endforeach;?><label class="col-md-3 form-label">Prioridade<select class="form-select mt-1" name="priority"><option>LOW</option><option selected>MEDIUM</option><option>HIGH</option></select></label><label class="col-md-3 form-label">Valor estimado<input class="form-control mt-1" type="number" step=".01" name="estimated_value"></label><label class="col-md-3 form-label">Probabilidade<input class="form-control mt-1" type="number" min="0" max="100" name="probability" value="10"></label><label class="col-md-3 form-label">Decisão prevista<input class="form-control mt-1" type="date" name="expected_decision_date"></label><label class="col-12 form-label">Notas<textarea class="form-control mt-1" name="notes"></textarea></label></div></div><div class="modal-footer"><button class="btn btn-outline-secondary" data-bs-dismiss="modal" type="button">Cancelar</button><button class="btn btn-primary">Criar lead</button></div></form></div></div>
<div class="modal fade" id="activityModal" tabindex="-1" aria-labelledby="activityModalTitle">
    <div class="modal-dialog">
        <form method="post" class="modal-content" action="<?=h($view === 'agenda' || $view === 'day' ? 'crm.php?'.http_build_query(['view'=>$view, 'filter'=>$filter]) : 'crm.php?view=agenda')?>">
            <?=csrf_input()?>
            <input type="hidden" name="action" value="save_activity">
            <input type="hidden" name="id">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="activityModalTitle">Nova atividade</h2>
                <button class="btn-close" data-bs-dismiss="modal" type="button" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <label class="form-label d-block">Tipo
                    <select class="form-select" name="type">
                        <?php foreach ($activityTypes as $type => $label): ?>
                            <option value="<?=h($type)?>"><?=h($label)?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="form-label d-block">Título<input class="form-control" name="title" required></label>
                <label class="form-label d-block">Descrição<textarea class="form-control" name="description"></textarea></label>
                <label class="form-label d-block">Prazo<input class="form-control" type="datetime-local" name="due_datetime"></label>
                <label class="form-label d-block">Prioridade
                    <select class="form-select" name="priority">
                        <option value="LOW">Baixa</option>
                        <option value="MEDIUM" selected>Normal</option>
                        <option value="HIGH">Alta</option>
                    </select>
                </label>
            </div>
            <div class="modal-footer"><button class="btn btn-primary">Guardar</button></div>
        </form>
    </div>
</div>
<script src="assets/crm.js?v=<?=h((string)(@filemtime(__DIR__.'/assets/crm.js')?:'1'))?>"></script>
<?php require __DIR__.'/partials/footer.php';?>
