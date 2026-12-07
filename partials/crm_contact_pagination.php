<?php
$current = $contactPage['page'];
$totalPages = $contactPage['pages'];
$visiblePages = array_unique(array_merge([1], range(max(1, $current - 1), min($totalPages, $current + 1)), [$totalPages]));
$pageUrl = function (int $page) use ($filters): string {
    return 'crm.php?'.http_build_query(['view'=>'contacts', 'page'=>$page] + $filters).'#crm-contact-results';
};
?>
<nav class="crm-contact-pagination" aria-label="<?=h($paginationLabel)?>">
    <p class="crm-contact-count">
        <strong><?=(int)$contactPage['first']?>–<?=(int)$contactPage['last']?></strong>
        de <?=h(number_format($contactPage['total'], 0, ',', ' '))?> <?=$contactPage['total'] === 1 ? 'contacto' : 'contactos'?>
    </p>
    <?php if ($totalPages > 1): ?>
        <ul class="crm-contact-pages">
            <?php if ($current > 1): ?>
                <li><a href="<?=h($pageUrl($current - 1))?>" rel="prev" aria-label="Página anterior"><i class="bi bi-chevron-left" aria-hidden="true"></i></a></li>
            <?php endif; ?>
            <?php $previous = 0; foreach ($visiblePages as $number): ?>
                <?php if ($number > $previous + 1): ?><li class="crm-contact-page-gap" aria-hidden="true">…</li><?php endif; ?>
                <?php if ($number === $current): ?>
                    <li><span aria-current="page" aria-label="Página <?=(int)$number?> de <?=(int)$totalPages?>"><?=(int)$number?></span></li>
                <?php else: ?>
                    <li><a href="<?=h($pageUrl($number))?>" aria-label="Página <?=(int)$number?>"><?=(int)$number?></a></li>
                <?php endif; ?>
                <?php $previous = $number; ?>
            <?php endforeach; ?>
            <?php if ($current < $totalPages): ?>
                <li><a href="<?=h($pageUrl($current + 1))?>" rel="next" aria-label="Página seguinte"><i class="bi bi-chevron-right" aria-hidden="true"></i></a></li>
            <?php endif; ?>
        </ul>
    <?php endif; ?>
</nav>
