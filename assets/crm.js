(function () {
  'use strict';
  var activityModal = document.getElementById('activityModal');
  if (activityModal) {
    activityModal.addEventListener('show.bs.modal', function (event) {
      var details = event.relatedTarget && event.relatedTarget.getAttribute('data-crm-activity');
      var form = activityModal.querySelector('form');
      if (event.relatedTarget) form.reset();
      form.elements.activity_target.disabled = Boolean(details);
      form.elements.activity_target.closest('div').hidden = Boolean(details);
      form.elements.action.value = details ? 'edit_activity' : 'save_activity';
      activityModal.querySelector('.modal-title').textContent = details ? 'Editar atividade' : 'Nova atividade';
      if (details) {
        var activity = JSON.parse(details);
        Object.keys(activity).forEach(function (field) {
          form.elements[field].value = activity[field];
        });
      }
    });
    activityModal.addEventListener('shown.bs.modal', function () {
      var select = document.getElementById('crm-activity-lead');
      if (!window.GesTisserSearchableSelect || !select) return;
      window.GesTisserSearchableSelect.init(select);
      var picker = select._gtSearchableSelect;
      if (!picker) return;
      select.setAttribute('aria-hidden', 'true');
      select.tabIndex = -1;
      if (picker.menu.parentNode !== activityModal) {
        activityModal.appendChild(picker.menu);
        picker.menu.addEventListener('keydown', function (event) {
          if (event.key === 'Escape') event.stopPropagation();
        });
        activityModal.addEventListener('hide.bs.modal', function () { picker.close(); });
      }
    });
    if (activityModal.querySelector('[role="alert"]')) {
      window.addEventListener('load', function () {
        if (window.bootstrap) window.bootstrap.Modal.getOrCreateInstance(activityModal).show();
      });
    }
  }
  document.querySelectorAll('.crm-contact-notes-panel').forEach(function (details) {
    details.addEventListener('toggle', function () {
      if (!details.open) return;
      var card = details.closest('.crm-contact-card');
      var notes = details.querySelector('.crm-contact-notes');
      var notesBounds = notes.getBoundingClientRect();
      var lineHeight = parseFloat(window.getComputedStyle(notes).lineHeight);
      var previewBottom = notesBounds.top + Math.min(notesBounds.height, lineHeight * 2);
      var cardBottom = card.getBoundingClientRect().top + card.clientTop + card.clientHeight;
      if (previewBottom > cardBottom) {
        card.scrollTop += Math.ceil(previewBottom - cardBottom) + 4;
      }
    });
  });
  var dragged = null;
  document.querySelectorAll('.crm-deal').forEach(function (card) {
    card.addEventListener('dragstart', function () { dragged = card; card.classList.add('is-dragging'); });
    card.addEventListener('dragend', function () { card.classList.remove('is-dragging'); dragged = null; });
  });
  document.querySelectorAll('.crm-column').forEach(function (column) {
    column.addEventListener('dragover', function (event) { event.preventDefault(); column.classList.add('is-over'); });
    column.addEventListener('dragleave', function () { column.classList.remove('is-over'); });
    column.addEventListener('drop', function () {
      column.classList.remove('is-over'); if (!dragged) return;
      var form = new FormData(); form.append('action', 'move_opportunity'); form.append('id', dragged.dataset.id); form.append('stage', column.dataset.stage);
      var token = document.querySelector('[name="_token"]'); if (token) form.append('_token', token.value);
      fetch('crm.php?view=pipeline', {method:'POST', body:form, headers:{Accept:'application/json'}}).then(function (r) { if (!r.ok) throw new Error(); return r.json(); }).then(function () { column.querySelector('.crm-dropzone').appendChild(dragged); }).catch(function () { window.alert('Não foi possível atualizar o pipeline.'); });
    });
  });
}());
