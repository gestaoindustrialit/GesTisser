<section class="crm-panel">
    <h3><?=count($leads)?> leads acessíveis</h3>
    <?php require __DIR__.'/crm_catalog_controls.php'; ?>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th>Empresa / contacto</th><th>Estado</th><th>Prioridade</th><th>Potencial</th><th>Responsável</th><th>Setor / zona</th><th>Última interação</th><th>Última visita</th></tr></thead>
            <tbody>
            <?php foreach ($leads as $leadRow): ?>
                <tr>
                    <td><a href="crm.php?view=lead&amp;id=<?=(int)$leadRow['id']?>"><?=h($leadRow['company'])?></a><small class="d-block text-muted"><?=h(implode(' · ', array_filter([$leadRow['contact_name'], $leadRow['email']])))?></small></td>
                    <td><span class="crm-pill"><?=h($leadRow['status'])?></span></td>
                    <td><?=h($leadRow['priority'])?></td>
                    <td><?=$money($leadRow['estimated_value'])?> · <?=(int)$leadRow['probability']?>%</td>
                    <td><?=h($leadRow['commercial_owner'] ?: $leadRow['assigned_name'])?></td>
                    <td><?=h(implode(' · ', array_filter([$leadRow['sector'], $leadRow['commercial_zone']])))?></td>
                    <td><?=h($leadRow['last_activity_at'] ?: $leadRow['created_at'])?></td>
                    <td><?=h($leadRow['last_visit_date'] ?: '—')?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
