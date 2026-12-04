<section class="crm-panel crm-contacts-panel" aria-labelledby="crm-contact-list-title">
    <h3 id="crm-contact-list-title">Contactos comerciais</h3>
    <?php require __DIR__.'/crm_catalog_controls.php'; ?>
    <?php if (!$contacts): ?><p>A pesquisa não devolveu contactos.</p><?php endif; ?>
    <div class="crm-contacts-grid">
        <?php foreach (array_slice($contacts, 0, 25) as $contact): ?>
        <article class="crm-contact-card">
            <?php
            $title = $contact['name'] ?: ($contact['company_name'] ?: ($contact['email'] ?: ($contact['mobile'] ?: $contact['phone'])));
            $company = $contact['company_name'] === $title ? '' : $contact['company_name'];
            $details = array_filter([$company, $contact['job_title'], $contact['department']]);
            ?>
            <h4><a href="crm.php?view=contact&amp;id=<?=(int)$contact['id']?>"><?=h((string)$title)?></a></h4>
            <?php if ($details): ?><p><?=h(implode(' · ', $details))?></p><?php endif; ?>
            <?php $contactSummary = array_filter([
                'Setor' => $contact['profile_sector'], 'País' => $contact['company_country'], 'Morada' => $contact['card_address'],
                'Localidade / Província' => $contact['locality'], 'Responsável comercial' => $contact['commercial_owner'],
                'Zona comercial' => $contact['commercial_zone'],
            ]); ?>
            <?php if ($contactSummary): ?>
                <dl class="crm-contact-company-details">
                    <?php foreach ($contactSummary as $label => $value): ?>
                        <div><dt><?=h($label)?></dt><dd><?=h($value)?></dd></div>
                    <?php endforeach; ?>
                </dl>
            <?php endif; ?>
            <div class="crm-contact-links">
                <?php if (filter_var($contact['email'], FILTER_VALIDATE_EMAIL)): ?>
                    <a href="mailto:<?=h(str_replace('%40', '@', rawurlencode($contact['email'])))?>"><i class="bi bi-envelope" aria-hidden="true"></i> <?=h($contact['email'])?></a>
                <?php endif; ?>
                <?php foreach (array_unique([$contact['mobile'], $contact['phone']]) as $number): ?>
                    <?php $dial = preg_replace('/[^0-9+]/', '', (string)$number); ?>
                    <?php if (preg_match('/^\+?[0-9]+$/D', $dial)): ?>
                        <a href="tel:<?=h($dial)?>"><i class="bi bi-telephone" aria-hidden="true"></i> <?=h($number)?></a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php if (!empty($contact['notes'])): ?>
                <details><summary>Notas</summary><p class="crm-contact-notes"><?=h($contact['notes'])?></p></details>
            <?php endif; ?>
        </article>
        <?php endforeach; ?>
    </div>
    <?php if ($contactPage > 1 || count($contacts) > 25): ?>
        <nav class="crm-contact-pagination" aria-label="Páginas de contactos">
            <?php $pageLink = 'crm.php?'.http_build_query(['view'=>'contacts'] + $filters).'&page='; ?>
            <?php if ($contactPage > 1): ?>
                <a class="btn btn-outline-primary crm-contact-control" href="<?=h($pageLink.($contactPage - 1))?>">Anterior</a>
            <?php endif; ?>
            <?php if (count($contacts) > 25): ?>
                <a class="btn btn-outline-primary crm-contact-control" href="<?=h($pageLink.($contactPage + 1))?>">Seguinte</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
