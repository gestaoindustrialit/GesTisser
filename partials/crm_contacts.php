<?php if ($canImportContacts): ?>
<section class="crm-panel crm-contacts-panel" aria-labelledby="crm-import-title">
    <h3 id="crm-import-title">Importar contactos</h3>
    <p>Carregue o Excel com a folha Contactos ou utilize o modelo CSV. Preencha um contacto por linha e indique pelo menos um nome, empresa, email, telefone ou telemóvel.</p>
    <a class="btn btn-outline-primary crm-contact-control" href="crm.php?view=contacts&amp;download=template">
        <i class="bi bi-download" aria-hidden="true"></i> Descarregar modelo CSV
    </a>
    <form class="crm-contacts-form" method="post" action="crm.php?view=contacts" enctype="multipart/form-data">
        <?=csrf_input()?>
        <input type="hidden" name="action" value="import_contacts">
        <div>
            <label class="form-label fw-semibold" for="crm-contacts-file">Ficheiro preenchido</label>
            <input class="form-control crm-contact-control" id="crm-contacts-file" type="file" name="contacts_file"
                   accept=".xlsx,.csv" aria-describedby="crm-contacts-file-help" required>
            <div class="form-text" id="crm-contacts-file-help">Excel ou CSV até 1 MB e 1 000 contactos por ficheiro.</div>
        </div>
        <button class="btn btn-primary crm-contact-control" type="submit">
            <i class="bi bi-upload" aria-hidden="true"></i> Importar contactos
        </button>
    </form>
</section>
<?php endif; ?>

<section class="crm-panel crm-contacts-panel" aria-labelledby="crm-contact-list-title">
    <h3 id="crm-contact-list-title">Contactos comerciais</h3>
    <form class="crm-contacts-form crm-contact-filters" method="get" action="crm.php" role="search">
        <input type="hidden" name="view" value="contacts">
        <div>
            <label for="crm-contact-search" class="form-label">Nome, empresa ou email</label>
            <input class="form-control crm-contact-control" id="crm-contact-search" type="search" name="q" value="<?=h($contactSearch)?>">
        </div>
        <div>
            <label for="crm-contact-sector" class="form-label">Setor da empresa</label>
            <input class="form-control crm-contact-control" id="crm-contact-sector" name="sector" value="<?=h($contactSector)?>">
        </div>
        <div>
            <label for="crm-contact-country" class="form-label">País</label>
            <input class="form-control crm-contact-control" id="crm-contact-country" name="country" value="<?=h($contactCountry)?>">
        </div>
        <button class="btn btn-outline-primary crm-contact-control" type="submit">Pesquisar</button>
    </form>
    <?php if (!$contacts): ?>
        <p class="mb-0 mt-3"><?=$contactSearch === '' && $contactSector === '' && $contactCountry === '' && $contactPage === 1 ? 'Ainda não há contactos.' : 'Não foram encontrados contactos nesta página.'?></p>
    <?php endif; ?>
    <div class="crm-contacts-grid">
        <?php foreach (array_slice($contacts, 0, 25) as $contact): ?>
        <article class="crm-contact-card">
            <?php
            $title = $contact['name'] ?: ($contact['company_name'] ?: ($contact['email'] ?: ($contact['mobile'] ?: $contact['phone'])));
            $company = $contact['company_name'] === $title ? '' : $contact['company_name'];
            $details = array_filter([$company, $contact['job_title'], $contact['department']]);
            ?>
            <h4><?=h((string)$title)?></h4>
            <?php if ($details): ?><p><?=h(implode(' · ', $details))?></p><?php endif; ?>
            <?php if ($contact['sector'] || $contact['company_country'] || $contact['card_address']): ?>
                <dl class="crm-contact-company-details">
                    <?php if ($contact['sector']): ?><div><dt>Setor</dt><dd><?=h($contact['sector'])?></dd></div><?php endif; ?>
                    <?php if ($contact['company_country']): ?><div><dt>País</dt><dd><?=h($contact['company_country'])?></dd></div><?php endif; ?>
                    <?php if ($contact['card_address']): ?><div><dt>Morada</dt><dd><?=h($contact['card_address'])?></dd></div><?php endif; ?>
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
            <?php $pageLink = 'crm.php?'.http_build_query([
                'view' => 'contacts', 'q' => $contactSearch, 'sector' => $contactSector, 'country' => $contactCountry,
            ]).'&page='; ?>
            <?php if ($contactPage > 1): ?>
                <a class="btn btn-outline-primary crm-contact-control" href="<?=h($pageLink.($contactPage - 1))?>">Anterior</a>
            <?php endif; ?>
            <?php if (count($contacts) > 25): ?>
                <a class="btn btn-outline-primary crm-contact-control" href="<?=h($pageLink.($contactPage + 1))?>">Seguinte</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
