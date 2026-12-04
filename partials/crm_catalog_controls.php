<?php $catalogName = ['contacts'=>'contactos', 'customers'=>'empresas', 'leads'=>'leads'][$view]; ?>
<div class="d-flex flex-wrap gap-2 mb-3">
    <?php if ($view === 'leads'): ?>
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#leadModal">Novo lead</button>
    <?php elseif ($canManage): ?>
        <a class="btn btn-primary" href="crm.php?view=<?=$view === 'contacts' ? 'contact' : 'company'?>"><?=$view === 'contacts' ? 'Novo contacto' : 'Nova empresa'?></a>
    <?php endif; ?>
    <a class="btn btn-outline-primary" href="<?=h('crm.php?'.http_build_query(['view'=>$view, 'download'=>'export'] + $filters))?>">Exportar CSV</a>
    <?php if ($canManage): ?>
        <a class="btn btn-outline-primary" href="crm.php?view=<?=h($view)?>&amp;download=template">Descarregar modelo CSV</a>
    <?php endif; ?>
</div>
<?php if ($canManage): ?>
    <details class="mb-3">
        <summary>Importar <?=h($catalogName)?></summary>
        <form class="row g-2 align-items-end mt-1" method="post" enctype="multipart/form-data" action="crm.php?view=<?=h($view)?>">
            <?=csrf_input()?><input type="hidden" name="action" value="import_catalog">
            <label class="col-sm-8 form-label mb-0">Ficheiro <?=$view === 'contacts' ? 'Excel ou CSV' : 'CSV'?>
                <input class="form-control" type="file" name="contacts_file" accept="<?=$view === 'contacts' ? '.csv,.xlsx' : '.csv'?>" required>
            </label>
            <div class="col-sm-auto"><button class="btn btn-primary" type="submit">Importar</button></div>
            <div class="form-text">Até 1 MB e 1 000 registos por ficheiro.</div>
        </form>
    </details>
<?php endif; ?>
<form method="get" action="crm.php" role="search" class="mb-3">
    <input type="hidden" name="view" value="<?=h($view)?>">
    <div class="row g-2 align-items-end">
        <?php foreach (['q'=>'Pesquisar', 'sector'=>'Setor de atividade', 'country'=>'País'] as $field => $label): ?>
            <label class="col-sm form-label mb-0"><?=h($label)?>
                <input class="form-control" type="<?=$field === 'q' ? 'search' : 'text'?>" name="<?=h($field)?>" value="<?=h($filters[$field] ?? '')?>">
            </label>
        <?php endforeach; ?>
    </div>
    <?php $advanced = array_diff_key(CrmCommercialProfile::FIELDS, ['sector'=>'']); ?>
    <details class="mt-2" <?=array_intersect_key($filters, $advanced) ? 'open' : ''?>>
        <summary>Filtros comerciais</summary>
        <div class="row g-2 mt-1">
            <?php foreach ($advanced as $field => $label): ?>
                <label class="col-sm-6 col-lg-3 form-label">
                    <?=h(['turnover_meur'=>'Volume mínimo (M€)', 'last_visit_date'=>'Última visita desde'][$field] ?? $label)?>
                    <?php if (in_array($field, CrmCommercialProfile::INTEREST, true)): ?>
                        <select class="form-select" name="<?=h($field)?>">
                            <option value="">Todos</option>
                            <?php foreach (CrmCommercialProfile::STATES as $state): ?>
                                <option <?=($filters[$field] ?? '') === $state ? 'selected' : ''?>><?=h($state)?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input class="form-control" name="<?=h($field)?>" value="<?=h($filters[$field] ?? '')?>" type="<?=$field === 'last_visit_date' ? 'date' : 'text'?>">
                    <?php endif; ?>
                </label>
            <?php endforeach; ?>
        </div>
    </details>
    <div class="mt-2 d-flex gap-2">
        <button class="btn btn-outline-primary" type="submit">Pesquisar</button>
        <?php if ($filters): ?><a class="btn btn-outline-secondary" href="crm.php?view=<?=h($view)?>">Limpar filtros</a><?php endif; ?>
    </div>
</form>
