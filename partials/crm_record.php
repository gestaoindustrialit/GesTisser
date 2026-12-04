<?php
$formType = $view === 'customer' ? 'company' : $view;
$catalog = ['company'=>'customers', 'lead'=>'leads', 'contact'=>'contacts'][$formType];
?>
<section class="crm-panel">
    <a href="crm.php?view=<?=h($catalog)?>">Voltar à listagem</a>
    <?php if ($detail === null): ?>
        <h3 class="mt-3">Ficha indisponível</h3>
    <?php else: ?>
        <?php
        $editing = isset($detail['id']);
        $title = $detail['name'] ?? $detail['company'] ?? '';
        if ($title === '') {
            $title = $detail['company_name'] ?? $detail['email'] ?? '';
        }
        $title = $title ?: ['company'=>'Nova empresa', 'lead'=>'Novo lead', 'contact'=>'Novo contacto'][$formType];
        $mayEdit = $formType === 'lead' ? $crm->canEditLead($detail) : $canManage;
        if ($mayEdit && $formType === 'contact' && !empty($detail['lead_id'])) {
            $associatedLead = $crm->leads([], (int)$detail['lead_id'])[0] ?? null;
            $mayEdit = $associatedLead && $crm->canEditLead($associatedLead);
        }
        $formRecord = $detail;
        if ($error !== '' && $requestMethod === 'POST' && ($_POST['action'] ?? '') === 'save_'.$formType) {
            $formRecord = array_filter($_POST, 'is_string') + $formRecord;
        }
        ?>
        <h3 class="mt-3"><?=h($title)?></h3>
        <?php if ($formType === 'lead'): ?>
            <p class="text-muted"><?=h($detail['status'])?> · <?=h($detail['assigned_name'])?></p>
        <?php endif; ?>
        <?php if ($mayEdit): ?>
            <details class="mb-3" <?=!$editing || $error !== '' || $formType === 'contact' ? 'open' : ''?>>
                <summary><?=$editing ? 'Editar ficha' : 'Preencher ficha'?></summary>
                <form method="post" class="mt-3">
                    <?=csrf_input()?><input type="hidden" name="action" value="save_<?=h($formType)?>">
                    <input type="hidden" name="record_id" value="<?=(int)($detail['id'] ?? 0)?>">
                    <?php if (!empty($detail['erp_customer_id'])): ?>
                        <input type="hidden" name="erp_customer_id" value="<?=(int)$detail['erp_customer_id']?>">
                    <?php endif; ?>
                    <?php require __DIR__.'/crm_record_fields.php'; ?>
                    <button class="btn btn-primary mt-2">Guardar</button>
                </form>
            </details>
        <?php endif; ?>
        <?php if ($editing || $view === 'customer'): ?>
            <?php $summaryFields = [
                'lead'=>['contact_name'=>'Contacto', 'email'=>'Email', 'phone'=>'Telefone', 'mobile'=>'Telemóvel',
                    'country'=>'País', 'district'=>'Distrito', 'tax_number'=>'NIF', 'source'=>'Origem', 'segment'=>'Segmento',
                    'potential'=>'Potencial', 'priority'=>'Prioridade', 'estimated_value'=>'Valor estimado',
                    'probability'=>'Probabilidade', 'expected_decision_date'=>'Decisão prevista', 'notes'=>'Notas'] + CrmCommercialProfile::FIELDS,
                'company'=>['country'=>'País'] + CrmCommercialProfile::FIELDS,
                'contact'=>['company_name'=>'Empresa', 'job_title'=>'Cargo', 'department'=>'Departamento', 'email'=>'Email',
                    'phone'=>'Telefone', 'mobile'=>'Telemóvel', 'card_address'=>'Morada', 'company_country'=>'País', 'notes'=>'Observações', 'profile_sector'=>'Setor de atividade'] + array_diff_key(CrmCommercialProfile::FIELDS, ['sector'=>'']),
            ][$formType]; ?>
            <dl class="row g-3">
                <?php foreach ($summaryFields as $field => $label): ?>
                    <div class="col-sm-6 col-lg-3">
                        <dt><?=h($label)?></dt><dd class="text-break"><?=h($detail[$field] ?? (in_array($field, CrmCommercialProfile::INTEREST, true) ? 'Desconhecido' : '—'))?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        <?php endif; ?>
        <?php if ($formType !== 'company' && !empty($detail['linked_company_id'] ?? $detail['company_id'] ?? null)): ?>
            <p><a href="crm.php?view=company&amp;id=<?=(int)($detail['linked_company_id'] ?? $detail['company_id'])?>">Abrir ficha da empresa</a></p>
        <?php endif; ?>
        <?php if ($formType === 'company' && !empty($detail['erp_customer_id'])): ?>
            <?php
            $erpMetrics = $pdo->prepare('SELECT COUNT(*) orders, MAX(po.created_at) last_order,
                COALESCE(SUM(po.planned_quantity * COALESCE(fp.sale_price, 0)), 0) commercial_value
                FROM erp_production_orders po LEFT JOIN erp_finished_products fp ON fp.id = po.finished_product_id WHERE po.customer_id = ?');
            $erpMetrics->execute([(int)$detail['erp_customer_id']]);
            $metrics = $erpMetrics->fetch(PDO::FETCH_ASSOC);
            ?>
            <p>
                <strong><?=$money($metrics['commercial_value'])?></strong> volume ERP ·
                <strong><?=(int)$metrics['orders']?></strong> encomendas ·
                Última compra <?=h($metrics['last_order'] ? date('d/m/Y', strtotime($metrics['last_order'])) : '—')?>
            </p>
            <p><a href="erp_customer.php?id=<?=(int)$detail['erp_customer_id']?>">Abrir ficha ERP</a></p>
        <?php endif; ?>
        <?php if ($formType === 'company' && $editing): ?>
            <h4>Contactos associados</h4>
            <?php if ($canManage): ?><a class="btn btn-sm btn-outline-primary mb-2" href="crm.php?view=contact&amp;company_id=<?=(int)$detail['id']?>">Adicionar contacto</a><?php endif; ?>
            <?php $associated = $crm->contacts('', 0, '', '', [], 0, (int)$detail['id']); ?>
            <ul class="mb-0">
                <?php foreach ($associated as $person): ?>
                    <li><a href="crm.php?view=contact&amp;id=<?=(int)$person['id']?>"><?=h($person['name'] ?: ($person['email'] ?: ($person['mobile'] ?: ($person['phone'] ?: $person['company_name']))))?></a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php endif; ?>
</section>
