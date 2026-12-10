<?php
$now = time();
$today = strtotime('today', $now);
$tomorrow = strtotime('tomorrow', $now);
$afterTomorrow = strtotime('+1 day', $tomorrow);
$filters = ['' => 'Tudo', 'tasks' => 'Tarefas pendentes', 'overdue' => 'Atrasadas', 'completed' => 'Concluídas'];
$groups = ['Atrasadas'=>[], 'Hoje'=>[], 'Amanhã'=>[], 'Próximas'=>[], 'Sem data'=>[], 'Concluídas'=>[]];

foreach ($activities as $activity) {
    $due = $activity['due_datetime'] ?: $activity['start_datetime'];
    $when = $due ? strtotime($due) : false;
    $pending = $activity['status'] === 'PENDING';
    $completed = $activity['status'] === 'COMPLETED' || !empty($activity['completed_at']);
    $overdue = $pending && $when !== false && $when < $now;
    if ($view === 'day' && (!$pending || $when === false || $when >= $tomorrow)) {
        continue;
    }
    if (($filter === 'tasks' && (!$pending || $activity['type'] !== 'TASK')) ||
        ($filter === 'overdue' && !$overdue) ||
        ($filter === 'completed' && !$completed)) {
        continue;
    }
    $activity['agenda_time'] = $when;
    if ($completed) {
        $group = 'Concluídas';
    } elseif ($overdue) {
        $group = 'Atrasadas';
    } elseif ($when === false) {
        $group = 'Sem data';
    } elseif ($when >= $today && $when < $tomorrow) {
        $group = 'Hoje';
    } elseif ($when >= $tomorrow && $when < $afterTomorrow) {
        $group = 'Amanhã';
    } else {
        $group = 'Próximas';
    }
    $groups[$group][] = $activity;
}
?>
<section class="crm-panel">
    <header>
        <h3><?=$view === 'day' ? 'Pendentes de hoje e atrasadas' : 'Atividades e tarefas'?></h3>
        <?php if ($view === 'day'): ?>
            <a href="crm.php?view=agenda">Abrir Agenda</a>
        <?php endif; ?>
    </header>
    <?php if ($view === 'agenda'): ?>
        <nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Filtros da agenda">
            <?php foreach ($filters as $key => $label): ?>
                <a class="btn btn-sm <?=$key === $filter ? 'btn-primary' : 'btn-outline-secondary'?>"
                   href="<?=h('crm.php?'.http_build_query(['view'=>'agenda', 'filter'=>$key]))?>"
                   <?=$key === $filter ? 'aria-current="true"' : ''?>><?=h($label)?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <?php if (!array_filter($groups)): ?>
        <p class="crm-empty">Sem atividades para mostrar.</p>
    <?php endif; ?>
    <?php foreach (array_filter($groups) as $group => $entries): ?>
        <h4 class="crm-group-title"><?=h($group)?></h4>
        <?php foreach ($entries as $activity): ?>
            <?php
            $activityId = (int)$activity['id'];
            $deadline = $activity['due_datetime'] ? strtotime($activity['due_datetime']) : false;
            $editData = [
                'id' => $activityId,
                'type' => $activity['type'],
                'title' => $activity['title'],
                'description' => (string)$activity['description'],
                'due_datetime' => $deadline === false ? '' : date('Y-m-d\TH:i', $deadline),
                'priority' => $activity['priority'],
            ];
            ?>
            <article class="crm-task">
                <time><?=h($activity['agenda_time'] === false ? '—' : date('d/m/Y H:i', $activity['agenda_time']))?></time>
                <span class="crm-type"><?=h($activityTypes[$activity['type']] ?? $activity['type'])?></span>
                <div>
                    <strong><?=h($activity['title'])?></strong>
                    <p><?=h((string)$activity['description'])?></p>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <?php if ($view === 'agenda'): ?>
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="modal"
                                data-bs-target="#activityModal" data-crm-activity="<?=h(json_encode($editData) ?: '{}')?>">Editar</button>
                    <?php endif; ?>
                    <?php if ($activity['status'] === 'PENDING'): ?>
                        <form method="post">
                            <?=csrf_input()?>
                            <input type="hidden" name="action" value="complete_activity">
                            <input type="hidden" name="id" value="<?=$activityId?>">
                            <button class="btn btn-sm btn-outline-success">Concluir</button>
                        </form>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    <?php endforeach; ?>
</section>
