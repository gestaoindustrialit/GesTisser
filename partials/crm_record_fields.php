<?php
$recordFields = [
    'lead' => [
        'company'=>'Empresa', 'contact_name'=>'Contacto', 'email'=>'Email', 'phone'=>'Telefone', 'mobile'=>'Telemóvel',
        'tax_number'=>'NIF', 'country'=>'País', 'district'=>'Distrito', 'source'=>'Origem', 'segment'=>'Segmento',
        'potential'=>'Potencial', 'priority'=>'Prioridade', 'estimated_value'=>'Valor estimado', 'probability'=>'Probabilidade',
        'expected_decision_date'=>'Decisão prevista', 'notes'=>'Notas',
    ] + CrmCommercialProfile::FIELDS,
    'company' => ['name'=>'Empresa', 'country'=>'País'] + CrmCommercialProfile::FIELDS,
    'contact' => [
        'name'=>'Nome', 'job_title'=>'Cargo no cartão', 'department'=>'Departamento', 'email'=>'Email', 'phone'=>'Telefone',
        'mobile'=>'Telemóvel', 'card_address'=>'Morada do cartão', 'country'=>'País', 'notes'=>'Observações',
    ],
][$formType];
$recordOptions = ['priority'=>['LOW', 'MEDIUM', 'HIGH']];
foreach (CrmCommercialProfile::INTEREST as $field) {
    $recordOptions[$field] = CrmCommercialProfile::STATES;
}
?>
<div class="row g-3">
    <?php if ($formType !== 'company'): ?>
        <label class="col-md-6 form-label">Empresa associada
            <select class="form-select mt-1" name="company_id">
                <option value="">Sem associação</option>
                <?php foreach ($companyOptions as $option): ?>
                    <option value="<?=(int)$option['id']?>" <?=(int)($formRecord['company_id'] ?? 0) === (int)$option['id'] ? 'selected' : ''?>>
                        <?=h($option['name'].($option['country'] ? ' · '.$option['country'] : ''))?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
    <?php endif; ?>
    <?php foreach ($recordFields as $field => $label): ?>
        <?php $value = (string)($formRecord[$field] ?? (['priority'=>'MEDIUM', 'probability'=>'10'][$field] ?? '')); ?>
        <label class="<?=$field === 'notes' ? 'col-12' : 'col-md-6 col-lg-4'?> form-label"><?=h($label)?>
            <?php if (isset($recordOptions[$field])): ?>
                <select class="form-select mt-1" name="<?=h($field)?>">
                    <?php if ($field !== 'priority'): ?><option value="">Por preencher</option><?php endif; ?>
                    <?php foreach ($recordOptions[$field] as $option): ?>
                        <option <?=$value === $option ? 'selected' : ''?>><?=h($option)?></option>
                    <?php endforeach; ?>
                </select>
            <?php elseif ($field === 'notes'): ?>
                <textarea class="form-control mt-1" name="notes"><?=h($value)?></textarea>
            <?php else: ?>
                <?php $type = ['last_visit_date'=>'date', 'expected_decision_date'=>'date', 'estimated_value'=>'number', 'probability'=>'number'][$field] ?? 'text'; ?>
                <input class="form-control mt-1" name="<?=h($field)?>" type="<?=$type?>" value="<?=h($value)?>"
                    <?=$field === 'estimated_value' ? 'step="0.01"' : ''?>
                    <?=$field === 'probability' ? 'min="0" max="100"' : ''?>
                    <?=$field === 'name' && $formType === 'company' ? 'required' : ''?>>
            <?php endif; ?>
        </label>
    <?php endforeach; ?>
</div>
