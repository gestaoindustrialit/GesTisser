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

    function fail(view) {
        if (current !== view) return;
        controls.hidden = true;
        stage.textContent = 'Não foi possível apresentar este documento na aplicação.';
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
            stage.replaceChildren(canvas);
            if (pageNumber !== view.shown) stage.scrollTop = stage.scrollLeft = 0;
            view.shown = pageNumber;
            page.cleanup();
        } catch (error) {
            if (version === view.version) fail(view);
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
            if (!response.ok || current !== view) return fail(view);
            const type = response.headers.get('Content-Type') || '';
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
                const [lib, data] = await Promise.all([import('./pdfjs/pdf.min.js'), response.arrayBuffer()]);
                if (current !== view) return;
                lib.GlobalWorkerOptions.workerSrc = new URL('assets/pdfjs/pdf.worker.min.js', document.baseURI).href;
                view.task = lib.getDocument({ data, isEvalSupported: false });
                view.pdf = await view.task.promise;
                if (current !== view) return;
                controls.hidden = false;
                draw(view);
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
