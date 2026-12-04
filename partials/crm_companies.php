<section class="crm-panel mb-3">
    <h3>Empresas CRM</h3>
    <?php require __DIR__.'/crm_catalog_controls.php'; ?>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th>Empresa</th><th>Setor</th><th>Localidade / Província</th><th>Responsável comercial</th><th>Zona comercial</th><th>Última visita</th></tr></thead>
            <tbody>
            <?php foreach ($crm->companies($filters) as $companyRow): ?>
                <tr>
                    <td><a href="crm.php?view=company&amp;id=<?=(int)$companyRow['id']?>"><?=h($companyRow['name'])?></a><small class="d-block text-muted"><?=h($companyRow['country'])?></small></td>
                    <?php foreach (['sector', 'locality', 'commercial_owner', 'commercial_zone', 'last_visit_date'] as $field): ?>
                        <td><?=h($companyRow[$field] ?: '—')?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
