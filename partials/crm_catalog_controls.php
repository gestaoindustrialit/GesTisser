<?php $catalogName = ['contacts'=>'contactos', 'customers'=>'empresas', 'leads'=>'leads'][$view]; ?>
<div class="crm-catalog-toolbar">
    <?php if ($view === 'leads'): ?>
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#leadModal"><i class="bi bi-person-plus" aria-hidden="true"></i> Novo lead</button>
    <?php elseif ($canManage): ?>
        <a class="btn btn-primary" href="crm.php?view=<?=$view === 'contacts' ? 'contact' : 'company'?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> <?=$view === 'contacts' ? 'Novo contacto' : 'Nova empresa'?></a>
    <?php endif; ?>
    <a class="btn btn-outline-primary" href="<?=h('crm.php?'.http_build_query(['view'=>$view, 'download'=>'export'] + $filters))?>"><i class="bi bi-box-arrow-up" aria-hidden="true"></i> Exportar CSV</a>
    <?php if ($canManage): ?>
        <a class="btn btn-outline-primary" href="crm.php?view=<?=h($view)?>&amp;download=template"><i class="bi bi-download" aria-hidden="true"></i> Descarregar modelo CSV</a>
    <?php endif; ?>
<?php if ($canManage): ?>
    <details class="crm-catalog-import" <?=!empty($error) && in_array($_POST['action'] ?? '', ['import_contacts', 'import_catalog'], true) ? 'open' : ''?>>
        <summary class="btn btn-outline-primary"><i class="bi bi-upload" aria-hidden="true"></i> Importar <?=h($catalogName)?> <i class="bi bi-chevron-down crm-disclosure-icon" aria-hidden="true"></i></summary>
        <form class="crm-import-form row g-2 align-items-end" method="post" enctype="multipart/form-data" action="crm.php?view=<?=h($view)?>">
            <?=csrf_input()?><input type="hidden" name="action" value="import_catalog">
            <label class="col-sm-8 form-label mb-0">Ficheiro <?=$view === 'contacts' ? 'Excel ou CSV' : 'CSV'?>
                <input class="form-control" type="file" name="contacts_file" accept="<?=$view === 'contacts' ? '.csv,.xlsx' : '.csv'?>" required>
            </label>
            <div class="col-sm-auto"><button class="btn btn-primary" type="submit">Importar</button></div>
            <div class="form-text">Até 1 MB e 1 000 registos por ficheiro.</div>
        </form>
    </details>
<?php endif; ?>
</div>
<form method="get" action="crm.php" role="search" class="crm-catalog-search">
    <input type="hidden" name="view" value="<?=h($view)?>">
    <div class="crm-catalog-search-fields">
        <?php foreach (['q'=>'Pesquisa', 'sector'=>'Setor de atividade', 'country'=>'País'] as $field => $label): ?>
            <label class="col-sm form-label mb-0"><?=h($label)?>
                <input class="form-control" type="<?=$field === 'q' ? 'search' : 'text'?>" name="<?=h($field)?>" value="<?=h($filters[$field] ?? '')?>">
            </label>
        <?php endforeach; ?>
        <button class="btn btn-primary" type="submit"><i class="bi bi-search" aria-hidden="true"></i> Pesquisar</button>
    </div>
    <?php $advanced = array_diff_key(CrmCommercialProfile::FIELDS, ['sector'=>'']); ?>
    <details class="crm-catalog-filters" <?=array_intersect_key($filters, $advanced) ? 'open' : ''?>>
        <summary><i class="bi bi-sliders" aria-hidden="true"></i> Filtros comerciais <i class="bi bi-chevron-down crm-disclosure-icon" aria-hidden="true"></i></summary>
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
    <?php if ($filters): ?><a class="crm-clear-filters" href="crm.php?view=<?=h($view)?>">Limpar filtros</a><?php endif; ?>
</form>
