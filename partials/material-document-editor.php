<?php
$materialId = (int) $selectedRawMaterial['id'];
$documentQuery = $pdo->prepare('SELECT * FROM erp_product_documents WHERE entity_type="raw_material" AND entity_id=? ORDER BY created_at DESC,id DESC');
$documentQuery->execute([$materialId]);
$materialDocuments = $documentQuery->fetchAll(PDO::FETCH_ASSOC);
?>
<section id="raw-material-documents" class="border-top mt-4 pt-3" aria-labelledby="material-documents-title">
  <h4 id="material-documents-title" class="h6">Documentos do material</h4>
  <?php if ($materialDocuments): ?>
  <ul class="list-group list-group-flush mb-3">
    <?php foreach ($materialDocuments as $document): ?>
    <li class="list-group-item px-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div>
        <strong><?=h($document['title'])?></strong>
        <div class="small text-muted">
          <?=h($document['document_type'].' · '.$document['status'])?>
          <?php if ($document['version'] !== null && $document['version'] !== ''): ?> · Versão <?=h($document['version'])?><?php endif; ?>
          <?php if (!empty($document['valid_until'])): ?> · Válido até <?=h($document['valid_until'])?><?php endif; ?>
        </div>
      </div>
      <?php if (ArticleDocument::absolutePath(__DIR__.'/..', (string) $document['file_url']) !== ''): ?>
      <a class="btn btn-sm btn-outline-secondary" href="erp.php?page=material_document&amp;id=<?=(int)$document['id']?>">Descarregar</a>
      <?php else: ?>
      <span class="text-muted small">Ficheiro indisponível</span>
      <?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php else: ?>
  <p class="text-muted">Sem documentos associados a este material.</p>
  <?php endif; ?>
  <form method="post" enctype="multipart/form-data" action="erp.php?page=raw_materials&amp;raw_material_id=<?=$materialId?>#raw-material-documents" class="row g-2">
    <?=csrf_input()?>
    <input type="hidden" name="action" value="attach_material_document">
    <input type="hidden" name="raw_material_id" value="<?=$materialId?>">
    <div class="col-md-4">
      <label class="form-label" for="material-document-title">Título *</label>
      <input id="material-document-title" name="document_title" class="form-control" required>
    </div>
    <div class="col-md-4">
      <label class="form-label" for="material-document-type">Tipo *</label>
      <select id="material-document-type" name="document_type" class="form-select" required>
        <option value="">Selecione…</option>
        <option>Ficha técnica</option><option>Ficha de dados de segurança</option><option>Certificado</option><option>Outro</option>
      </select>
    </div>
    <div class="col-md-2">
      <label class="form-label" for="material-document-version">Versão</label>
      <input id="material-document-version" name="document_version" class="form-control">
    </div>
    <div class="col-md-2">
      <label class="form-label" for="material-document-validity">Validade</label>
      <input id="material-document-validity" name="document_valid_until" type="date" class="form-control">
    </div>
    <div class="col-md-5">
      <label class="form-label" for="material-document-file">Ficheiro *</label>
      <input id="material-document-file" name="material_document" type="file" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp" aria-describedby="material-document-formats" required>
      <div id="material-document-formats" class="form-text">PDF, JPG, PNG ou WEBP até 10 MB.</div>
    </div>
    <div class="col-md-5">
      <label class="form-label" for="material-document-notes">Observações</label>
      <input id="material-document-notes" name="document_notes" class="form-control">
    </div>
    <div class="col-md-2 align-self-start pt-md-4">
      <button class="btn btn-outline-primary mt-md-2">Anexar documento</button>
    </div>
  </form>
</section>
