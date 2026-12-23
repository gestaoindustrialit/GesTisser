(() => {
    const modal = document.getElementById('machineDocsModal');
    if (!modal) return;
    // Keep the viewer outside the scaled Shopfloor workspace.
    document.body.appendChild(modal);
    const dialog = modal.querySelector('.modal-dialog');
    const list = modal.querySelector('.modal-body');
    const title = modal.querySelector('h2');
    const heading = title.textContent;
    const back = modal.querySelector('#docsBack');
    const preview = modal.querySelector('#docsPreview');
    const controls = modal.querySelector('#docsControls');
    const [prev, next, minus, fit, plus] = controls.querySelectorAll('button');
    const stage = modal.querySelector('#docsStage');
    let current;
    let compatibility;

    // Classic bundle includes the PDF worker for WebViews without module workers.
    function compatibleReader() {
        if (!compatibility) {
            compatibility = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = 'assets/pdfjs/compat.js?v=41038-1';
                script.onload = () => {
                    if (window.pdfjsLib && window.pdfjsWorker) resolve(window.pdfjsLib);
                    else reject(new Error('PDF compatibility'));
                };
                script.onerror = reject;
                document.head.appendChild(script);
            }).catch(error => {
                compatibility = null;
                throw error;
            });
        }
        return compatibility;
    }

    async function loadPdf(view, data, legacy) {
        const lib = legacy ? await compatibleReader() : await import('./pdfjs/pdf.min.js?v=41038-1');
        if (current !== view) return;
        if (!legacy) {
            lib.GlobalWorkerOptions.workerSrc = new URL('assets/pdfjs/pdf.worker.min.js?v=41038-1', document.baseURI).href;
        }
        view.task = lib.getDocument({ data, isEvalSupported: false });
        view.pdf = await view.task.promise;
        if (current !== view) return;
        controls.hidden = false;
        draw(view);
    }

    function requestError(response) {
        if (response.status === 403) {
            return response.headers.get('X-Shopfloor-Error') === 'profile'
                ? 'Este perfil não tem acesso ao Shopfloor. (403-P)'
                : 'O servidor recusou o pedido do documento. (403-S)';
        }
        return 'Documento indisponível (HTTP ' + response.status + '). Confirme o posto selecionado.';
    }

    async function retryPdf(view) {
        if (current !== view) return;
        if (view.legacy) return fail(view, 'Não foi possível ler o PDF. Verifique o ficheiro ou atualize a aplicação. (PDF-02)');
        view.legacy = true;
        view.version++;
        controls.hidden = true;
        stage.textContent = 'A abrir em modo de compatibilidade…';
        view.pdf = null;
        if (view.task) view.task.destroy().catch(() => {});
        try {
            // The first worker may have transferred ownership of the buffer.
            const response = await fetch(view.button.dataset.source, { signal: view.abort.signal, cache: 'no-store' });
            if (!response.ok) return fail(view, requestError(response));
            await loadPdf(view, await response.arrayBuffer(), true);
        } catch (error) {
            fail(view, 'Não foi possível iniciar o leitor de PDF. (PDF-01)');
        }
    }

    function reset() {
        const old = current;
        current = null;
        if (old) {
            old.abort.abort();
            if (old.render) old.render.cancel();
            if (old.task) old.task.destroy().catch(() => {});
        }
        stage.textContent = '';
        controls.hidden = preview.hidden = back.hidden = true;
        list.hidden = false;
        dialog.classList.remove('modal-fullscreen');
        title.textContent = heading;
        if (old && modal.classList.contains('show')) old.button.focus();
    }

    function fail(view, message) {
        if (current !== view) return;
        controls.hidden = true;
        stage.textContent = message || 'Não foi possível apresentar este documento na aplicação.';
    }

    async function draw(view) {
        const pageNumber = view.number;
        const version = ++view.version;
        if (view.render) view.render.cancel();
        fit.textContent = Math.round(view.zoom * 100) + '%';
        prev.disabled = pageNumber === 1;
        next.disabled = pageNumber === view.pdf.numPages;
        minus.disabled = view.zoom <= 0.5;
        plus.disabled = view.zoom >= 3;
        controls.querySelector('span').textContent = pageNumber + ' / ' + view.pdf.numPages;
        try {
            const page = await view.pdf.getPage(pageNumber);
            if (view !== current || version !== view.version) return;
            const size = page.getViewport({ scale: 1 });
            const fitWidth = Math.min(stage.clientWidth - 24, (stage.clientHeight - 24) * size.width / size.height);
            const width = Math.max(1, fitWidth) * view.zoom;
            const height = width * size.height / size.width;
            // Keep each bitmap within the tablet's memory budget.
            const ratio = Math.min(window.devicePixelRatio || 1, 8192 / Math.max(width, height),
                Math.sqrt(6000000 / (width * height)));
            const viewport = page.getViewport({ scale: width * ratio / size.width });
            const canvas = document.createElement('canvas');
            canvas.width = Math.ceil(viewport.width);
            canvas.height = Math.ceil(viewport.height);
            canvas.style.width = width + 'px';
            view.render = page.render({ canvasContext: canvas.getContext('2d'), viewport });
            await view.render.promise;
            if (view !== current || version !== view.version) return;
            stage.textContent = '';
            stage.appendChild(canvas);
            if (pageNumber !== view.shown) stage.scrollTop = stage.scrollLeft = 0;
            view.shown = pageNumber;
            page.cleanup();
        } catch (error) {
            if (version === view.version) retryPdf(view);
        }
    }

    async function open(button) {
        const url = button.dataset.source;
        const view = current = { button, abort: new AbortController(), number: 1, zoom: 1, version: 0 };
        list.hidden = true;
        preview.hidden = back.hidden = false;
        title.textContent = button.textContent.trim();
        dialog.classList.add('modal-fullscreen');
        back.focus();
        stage.textContent = 'A carregar…';
        try {
            const path = new URL(url, location.href).pathname;
            if (button.hasAttribute('data-manual') && !/\.pdf$/i.test(path)) {
                const frame = document.createElement('iframe');
                frame.setAttribute('sandbox', 'allow-scripts');
                frame.referrerPolicy = 'no-referrer';
                frame.title = title.textContent;
                frame.className = 'w-100 h-100 border-0';
                frame.src = url;
                stage.replaceChildren(frame);
                return;
            }
            const response = await fetch(url, { signal: view.abort.signal });
            if (current !== view) return;
            if (!response.ok) return fail(view, requestError(response));
            if (response.redirected && /login\.php/.test(response.url)) return fail(view, 'Sessão expirada. Volte a entrar.');
            const type = response.headers.get('Content-Type') || '';
            if (/^text\/html/i.test(type) && !button.hasAttribute('data-manual')) {
                return fail(view, 'O servidor devolveu uma página em vez do documento. Volte a entrar no Shopfloor. (PDF-03)');
            }
            if (/^image\/(png|jpeg|webp)/i.test(type)) {
                const img = new Image();
                img.alt = title.textContent;
                img.className = 'w-100';
                img.onerror = () => fail(view);
                img.src = url;
                stage.replaceChildren(img);
            } else if (/^text\/(plain|csv)/i.test(type)) {
                const pre = document.createElement('pre');
                pre.className = 'text-start p-3';
                pre.textContent = await response.text();
                if (current === view) stage.replaceChildren(pre);
            } else if (/^application\/pdf/i.test(type) || /\.pdf$/i.test(title.textContent) || /\.pdf$/i.test(path)) {
                try {
                    view.legacy = !!compatibility;
                    await loadPdf(view, await response.arrayBuffer(), view.legacy);
                } catch (error) {
                    retryPdf(view);
                }
            } else {
                stage.textContent = 'Este formato não permite pré-visualização. Peça uma versão em PDF.';
            }
        } catch (error) { fail(view); }
    }

    list.querySelectorAll('[data-source]').forEach(button => button.onclick = () => open(button));
    prev.onclick = () => { current.number--; draw(current); };
    next.onclick = () => { current.number++; draw(current); };
    minus.onclick = () => { current.zoom -= 0.25; draw(current); };
    fit.onclick = () => { current.zoom = 1; draw(current); };
    plus.onclick = () => { current.zoom += 0.25; draw(current); };
    back.onclick = reset;
    modal.addEventListener('hidden.bs.modal', reset);
    let resize;
    window.addEventListener('resize', () => {
        clearTimeout(resize);
        resize = setTimeout(() => { if (current && current.pdf) draw(current); }, 150);
    });
})();
