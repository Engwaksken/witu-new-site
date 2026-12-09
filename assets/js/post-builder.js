/*
 * Blog post builder for admin/news-blog.php.
 *
 * A post is a list of sections; each section has 1-4 columns; each column holds
 * content blocks (heading, text, image, gallery, video, audio, button, quote,
 * file, divider, spacer, HTML). The layout is saved as JSON (builder_json) so
 * it can be edited again, and as rendered HTML (content) which blog-post.php
 * prints. Both the editor canvas and the public page style the HTML with
 * assets/css/post-builder.css.
 */
(function () {
    'use strict';

    const root = document.getElementById('pbEditor');
    if (!root) return;

    const config = window.PB_CONFIG || {};
    const canvas = document.getElementById('pbCanvas');
    const panel = document.getElementById('pbPanel');
    const panelTitle = document.getElementById('pbPanelTitle');
    const frame = document.getElementById('pbFrame');
    const form = document.getElementById('postForm');

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    const uid = (p) => p + '_' + Math.random().toString(36).slice(2, 9);
    const clone = (v) => JSON.parse(JSON.stringify(v));
    const clamp = (v, min, max, fallback) => {
        const n = parseFloat(v);
        return Number.isFinite(n) ? Math.min(max, Math.max(min, n)) : fallback;
    };

    function esc(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function safeUrl(value) {
        const url = String(value ?? '').trim();
        if (url === '') return '';
        if (/^(https?:|mailto:|tel:)/i.test(url)) return url;
        if (/^[/#?.]/.test(url)) return url;
        if (/^[a-z][a-z0-9+.-]*:/i.test(url)) return '';
        // A bare "www.example.org/..." address: the first part is a host name.
        if (/^[a-z0-9-]+(\.[a-z0-9-]+)+(?=[/:?#]|$)/i.test(url) && !/\.(jpe?g|png|gif|webp|svg|pdf|mp[34]|webm)$/i.test(url.split(/[/?#]/)[0])) {
            return 'https://' + url;
        }
        // A site path such as "uploads/blog/photo.jpg": make it root-relative so it
        // points at the same file from the admin editor and the public post.
        return '/' + url;
    }

    function safeColor(value) {
        const c = String(value ?? '').trim();
        if (/^#[0-9a-f]{3,8}$/i.test(c)) return c;
        if (/^rgba?\(\s*[\d.\s,%]+\)$/i.test(c)) return c;
        if (/^[a-z]{3,20}$/i.test(c)) return c;
        return '';
    }

    function styleVars(vars) {
        return Object.entries(vars)
            .filter(([, v]) => v !== '' && v !== null && v !== undefined)
            .map(([k, v]) => k + ':' + v)
            .join(';');
    }

    function px(v) {
        const n = parseFloat(v);
        return Number.isFinite(n) && n > 0 ? n + 'px' : '';
    }

    function fileExt(url) {
        const m = String(url || '').split('?')[0].match(/\.([a-z0-9]{2,5})$/i);
        return m ? m[1].toUpperCase() : 'FILE';
    }

    function humanBytes(bytes) {
        if (!bytes) return '';
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(bytes >= 10485760 ? 0 : 1) + ' MB';
        return Math.round(bytes / 1024) + ' KB';
    }

    /** Turns a YouTube or Vimeo link into an embeddable player URL. */
    function embedUrl(url, opts) {
        const u = String(url || '').trim();
        let m = u.match(/(?:youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{6,})/);
        if (m) {
            const p = new URLSearchParams({ rel: '0' });
            if (opts.autoplay) { p.set('autoplay', '1'); p.set('mute', '1'); }
            if (opts.loop) { p.set('loop', '1'); p.set('playlist', m[1]); }
            return 'https://www.youtube-nocookie.com/embed/' + m[1] + '?' + p;
        }
        m = u.match(/vimeo\.com\/(?:video\/)?(\d+)/);
        if (m) {
            const p = new URLSearchParams();
            if (opts.autoplay) { p.set('autoplay', '1'); p.set('muted', '1'); }
            if (opts.loop) p.set('loop', '1');
            return 'https://player.vimeo.com/video/' + m[1] + (p.toString() ? '?' + p : '');
        }
        return '';
    }

    const isDirectVideo = (url) => /\.(mp4|webm|m4v|ogv)(\?|$)/i.test(String(url || ''));

    /* ------------------------------------------------------------------ */
    /* Model                                                               */
    /* ------------------------------------------------------------------ */

    const PRESETS = {
        '100': [1],
        '50-50': [1, 1],
        '66-33': [2, 1],
        '33-66': [1, 2],
        '33-33-33': [1, 1, 1],
        '25-25-25-25': [1, 1, 1, 1],
    };

    const BLOCKS = {
        heading: { label: 'Heading', icon: 'fa-heading', defaults: { text: 'Section heading', level: 'h2', size: 0, color: '' } },
        text: { label: 'Text', icon: 'fa-paragraph', defaults: { html: '<p>Start writing your story here. Select this block to edit the text.</p>', size: 0, color: '' } },
        image: { label: 'Image', icon: 'fa-image', defaults: { src: '', alt: '', caption: '', width: 100, imgRadius: 12, link: '' } },
        gallery: { label: 'Gallery', icon: 'fa-images', defaults: { images: [], cols: 3, gap: 10, ratio: '1 / 1', imgRadius: 10 } },
        video: { label: 'Video', icon: 'fa-film', defaults: { source: 'url', url: '', src: '', poster: '', ratio: '16 / 9', autoplay: false, loop: false, caption: '', imgRadius: 12 } },
        audio: { label: 'Audio', icon: 'fa-music', defaults: { src: '', title: '' } },
        button: { label: 'Button', icon: 'fa-hand-pointer', defaults: { text: 'Learn more', url: '', newTab: false, btnBg: '#f86505', btnColor: '#ffffff', btnRadius: 999 } },
        quote: { label: 'Quote', icon: 'fa-quote-left', defaults: { text: 'A powerful quote from someone in the story.', cite: '', accent: '#f86505' } },
        file: { label: 'File', icon: 'fa-file-arrow-down', defaults: { src: '', label: '', note: '' } },
        divider: { label: 'Divider', icon: 'fa-minus', defaults: { line: '#e2e8f0', thickness: 1, width: 100 } },
        spacer: { label: 'Spacer', icon: 'fa-arrows-up-down', defaults: { height: 40 } },
        html: { label: 'HTML', icon: 'fa-code', defaults: { html: '' } },
    };

    const COMMON = { align: 'left', bg: '', pad: 0, radius: 0, hideMobile: false, hideDesktop: false };

    function newBlock(type, extra) {
        return { id: uid('b'), type, ...COMMON, ...clone(BLOCKS[type].defaults), ...(extra || {}) };
    }

    function newColumn(blocks) {
        return { id: uid('c'), bg: '', pad: 0, radius: 0, blocks: blocks || [] };
    }

    function newSection(preset, columnsBlocks) {
        const sizes = PRESETS[preset] || PRESETS['100'];
        return {
            id: uid('s'),
            preset: PRESETS[preset] ? preset : '100',
            bg: '', bgImage: '', overlay: '', color: '',
            padY: 0, padX: 0, radius: 0, gap: 24, valign: 'start',
            hideMobile: false, hideDesktop: false,
            columns: sizes.map((_, i) => newColumn((columnsBlocks && columnsBlocks[i]) || [])),
        };
    }

    function normalise(raw) {
        const d = raw && typeof raw === 'object' ? raw : {};
        const doc = { version: 1, page: { layout: 'article', ...(d.page || {}) }, sections: [] };
        (Array.isArray(d.sections) ? d.sections : []).forEach((s) => {
            const sec = { ...newSection(s.preset), ...s };
            sec.columns = (Array.isArray(s.columns) ? s.columns : []).map((c) => {
                const col = { ...newColumn(), ...c };
                col.blocks = (Array.isArray(c.blocks) ? c.blocks : [])
                    .filter((b) => b && BLOCKS[b.type])
                    .map((b) => ({ ...COMMON, ...clone(BLOCKS[b.type].defaults), ...b }));
                return col;
            });
            if (!sec.columns.length) sec.columns = [newColumn()];
            doc.sections.push(sec);
        });
        return doc;
    }

    let doc = config.builder ? normalise(config.builder) : normalise({});

    // Older posts were written as a single HTML field: open them as one text block.
    if (!config.builder && config.legacyHtml && config.legacyHtml.trim() !== '') {
        doc.sections.push(newSection('100', [[newBlock('text', { html: config.legacyHtml })]]));
    }

    let selected = null; // {type:'section'|'column'|'block', s, c, b}
    let device = 'desktop';
    let previewMode = false;

    /* ------------------------------------------------------------------ */
    /* History                                                             */
    /* ------------------------------------------------------------------ */

    const history = { stack: [JSON.stringify(doc)], index: 0 };
    let commitTimer = null;
    let dirty = false;

    function commit() {
        clearTimeout(commitTimer);
        const snap = JSON.stringify(doc);
        if (snap === history.stack[history.index]) return;
        history.stack = history.stack.slice(0, history.index + 1);
        history.stack.push(snap);
        if (history.stack.length > 80) history.stack.shift();
        history.index = history.stack.length - 1;
        dirty = true;
        updateHistoryButtons();
    }

    function commitSoon() {
        dirty = true;
        clearTimeout(commitTimer);
        commitTimer = setTimeout(commit, 500);
    }

    function step(delta) {
        commit();
        const i = history.index + delta;
        if (i < 0 || i >= history.stack.length) return;
        history.index = i;
        doc = normalise(JSON.parse(history.stack[i]));
        if (selected && !target(selected)) selected = null;
        renderAll();
        updateHistoryButtons();
    }

    function updateHistoryButtons() {
        const u = root.querySelector('[data-pb="undo"]');
        const r = root.querySelector('[data-pb="redo"]');
        if (u) u.disabled = history.index <= 0;
        if (r) r.disabled = history.index >= history.stack.length - 1;
    }

    /* ------------------------------------------------------------------ */
    /* Rendering (shared by the canvas and the saved HTML)                 */
    /* ------------------------------------------------------------------ */

    function hideClasses(o) {
        return (o.hideMobile ? ' pb-hide-mobile' : '') + (o.hideDesktop ? ' pb-hide-desktop' : '');
    }

    function renderBlockInner(b, editing) {
        switch (b.type) {
            case 'heading': {
                const level = ['h1', 'h2', 'h3', 'h4'].includes(b.level) ? b.level : 'h2';
                const style = styleVars({ 'font-size': px(b.size) });
                return `<${level} class="pb-heading"${style ? ` style="${style}"` : ''}>${esc(b.text).replace(/\n/g, '<br>')}</${level}>`;
            }
            case 'text': {
                const style = styleVars({ 'font-size': px(b.size) });
                return `<div class="pb-text"${style ? ` style="${style}"` : ''}>${b.html || ''}</div>`;
            }
            case 'image': {
                const src = safeUrl(b.src);
                if (!src) return editing ? placeholder('fa-image', 'Choose an image') : '';
                let img = `<img src="${esc(src)}" alt="${esc(b.alt)}" loading="lazy">`;
                const link = safeUrl(b.link);
                if (link) img = `<a href="${esc(link)}">${img}</a>`;
                const cap = b.caption ? `<figcaption>${esc(b.caption)}</figcaption>` : '';
                const style = styleVars({ '--pb-width': clamp(b.width, 10, 100, 100) + '%', '--pb-img-radius': px(b.imgRadius) });
                return `<figure class="pb-figure" style="${style}">${img}${cap}</figure>`;
            }
            case 'gallery': {
                const imgs = (b.images || []).filter((i) => safeUrl(i.src));
                if (!imgs.length) return editing ? placeholder('fa-images', 'Add gallery images') : '';
                const natural = b.ratio === 'auto';
                const style = styleVars({
                    '--pb-gallery-cols': clamp(b.cols, 1, 6, 3),
                    '--pb-gallery-gap': clamp(b.gap, 0, 40, 10) + 'px',
                    '--pb-gallery-ratio': natural ? 'auto' : esc(b.ratio || '1 / 1'),
                    '--pb-img-radius': px(b.imgRadius),
                });
                return `<div class="pb-gallery${natural ? ' pb-gallery--natural' : ''}" style="${style}">` +
                    imgs.map((i) => `<a href="${esc(safeUrl(i.src))}" target="_blank" rel="noopener"><img src="${esc(safeUrl(i.src))}" alt="${esc(i.alt || '')}" loading="lazy"></a>`).join('') +
                    '</div>';
            }
            case 'video': {
                const style = styleVars({ '--pb-ratio': esc(b.ratio || '16 / 9'), '--pb-img-radius': px(b.imgRadius) });
                const cap = b.caption ? `<div class="pb-caption">${esc(b.caption)}</div>` : '';
                const fileSrc = b.source === 'upload' ? safeUrl(b.src) : (isDirectVideo(b.url) ? safeUrl(b.url) : '');
                if (fileSrc) {
                    const poster = safeUrl(b.poster);
                    const attrs = ['controls', 'playsinline', 'preload="metadata"'];
                    if (b.autoplay && !editing) attrs.push('autoplay', 'muted');
                    if (b.loop) attrs.push('loop');
                    if (poster) attrs.push(`poster="${esc(poster)}"`);
                    return `<div class="pb-video" style="${style}"><video src="${esc(fileSrc)}" ${attrs.join(' ')}></video></div>${cap}`;
                }
                const embed = b.source === 'url' ? embedUrl(b.url, { autoplay: b.autoplay && !editing, loop: b.loop }) : '';
                if (embed) {
                    return `<div class="pb-video" style="${style}"><iframe src="${esc(embed)}" title="${esc(b.caption || 'Video')}" loading="lazy" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen" allowfullscreen></iframe></div>${cap}`;
                }
                return editing ? placeholder('fa-film', b.url ? 'Use a YouTube or Vimeo link, or upload a video' : 'Paste a YouTube/Vimeo link or upload a video') : '';
            }
            case 'audio': {
                const src = safeUrl(b.src);
                if (!src) return editing ? placeholder('fa-music', 'Upload an audio file') : '';
                return `<div class="pb-audio">${b.title ? `<strong>${esc(b.title)}</strong>` : ''}<audio src="${esc(src)}" controls preload="metadata"></audio></div>`;
            }
            case 'button': {
                const url = safeUrl(b.url) || '#';
                const style = styleVars({
                    '--pb-btn-bg': safeColor(b.btnBg),
                    '--pb-btn-color': safeColor(b.btnColor),
                    '--pb-btn-radius': clamp(b.btnRadius, 0, 999, 999) + 'px',
                });
                const tab = b.newTab ? ' target="_blank" rel="noopener"' : '';
                return `<a class="pb-button" href="${esc(url)}"${tab} style="${style}">${esc(b.text)}</a>`;
            }
            case 'quote': {
                const style = styleVars({ '--pb-accent': safeColor(b.accent) });
                return `<blockquote class="pb-quote" style="${style}"><p>${esc(b.text).replace(/\n/g, '<br>')}</p>${b.cite ? `<cite>${esc(b.cite)}</cite>` : ''}</blockquote>`;
            }
            case 'file': {
                const src = safeUrl(b.src);
                if (!src) return editing ? placeholder('fa-file-arrow-down', 'Upload a file to download') : '';
                const label = b.label || decodeURIComponent(src.split('/').pop().replace(/_\d{8}_\d{6}_[a-f0-9]+(?=\.)/i, ''));
                return `<a class="pb-file" href="${esc(src)}" download target="_blank" rel="noopener">` +
                    `<span class="pb-file-icon">${esc(fileExt(src))}</span>` +
                    `<span class="pb-file-text"><strong>${esc(label)}</strong>${b.note ? `<small>${esc(b.note)}</small>` : ''}</span>` +
                    '<span class="pb-file-go">Download &darr;</span></a>';
            }
            case 'divider': {
                const style = styleVars({
                    '--pb-line': safeColor(b.line),
                    '--pb-thickness': clamp(b.thickness, 1, 12, 1) + 'px',
                    '--pb-width': clamp(b.width, 5, 100, 100) + '%',
                });
                return `<hr class="pb-divider" style="${style}">`;
            }
            case 'spacer':
                return `<div class="pb-spacer" style="--pb-height:${clamp(b.height, 4, 400, 40)}px"></div>`;
            case 'html':
                if (!String(b.html || '').trim()) return editing ? placeholder('fa-code', 'Add custom HTML or an embed code') : '';
                return `<div class="pb-embed">${b.html}</div>`;
        }
        return '';
    }

    function placeholder(icon, text) {
        return `<div class="pbe-placeholder"><i class="fas ${icon}"></i><span>${esc(text)}</span></div>`;
    }

    function blockAttrs(b) {
        return {
            cls: 'pb-block pb-block-' + b.type + hideClasses(b),
            style: styleVars({
                '--pb-align': ['left', 'center', 'right'].includes(b.align) ? b.align : '',
                '--pb-bg': safeColor(b.bg),
                '--pb-pad': px(b.pad),
                '--pb-radius': px(b.radius),
                '--pb-text': safeColor(b.color),
            }),
        };
    }

    function sectionAttrs(s) {
        const bgImage = safeUrl(s.bgImage);
        const overlay = safeColor(s.overlay);
        const cols = (PRESETS[s.preset] || [1]).map((n) => n + 'fr').join(' ');
        return {
            cls: 'pb-section' + (overlay && bgImage ? ' has-overlay' : '') + hideClasses(s),
            style: styleVars({
                '--pb-bg': safeColor(s.bg),
                '--pb-color': safeColor(s.color),
                '--pb-pad-y': px(s.padY),
                '--pb-pad-x': px(s.padX),
                '--pb-radius': px(s.radius),
                '--pb-overlay': bgImage ? overlay : '',
                'background-image': bgImage ? `url('${esc(bgImage).replace(/'/g, '%27')}')` : '',
            }),
            rowStyle: styleVars({
                '--pb-cols': cols,
                '--pb-gap': clamp(s.gap, 0, 80, 24) + 'px',
                '--pb-valign': ['start', 'center', 'end', 'stretch'].includes(s.valign) ? s.valign : '',
            }),
        };
    }

    function columnStyle(c) {
        return styleVars({ '--pb-bg': safeColor(c.bg), '--pb-pad': px(c.pad), '--pb-radius': px(c.radius) });
    }

    /** The HTML saved to news_blog.content. */
    function renderOutput() {
        const sections = doc.sections.map((s) => {
            const a = sectionAttrs(s);
            const cols = s.columns.map((c) => {
                const blocks = c.blocks.map((b) => {
                    const inner = renderBlockInner(b, false);
                    if (!inner) return '';
                    const ba = blockAttrs(b);
                    return `<div class="${ba.cls}"${ba.style ? ` style="${ba.style}"` : ''}>${inner}</div>`;
                }).join('');
                const cs = columnStyle(c);
                return `<div class="pb-col"${cs ? ` style="${cs}"` : ''}>${blocks}</div>`;
            }).join('');
            return `<section class="${a.cls}"${a.style ? ` style="${a.style}"` : ''}><div class="pb-row" style="${a.rowStyle}">${cols}</div></section>`;
        }).join('\n');
        return `<div class="pb-doc" data-pb-layout="${esc(doc.page.layout)}">\n${sections}\n</div>`;
    }

    /* ------------------------------------------------------------------ */
    /* Canvas                                                              */
    /* ------------------------------------------------------------------ */

    function blockEditorHtml(b, s, c, i) {
        const ba = blockAttrs(b);
        const isSel = selected && selected.type === 'block' && selected.s === s && selected.c === c && selected.b === i;
        return `<div class="${ba.cls} pbe-block${isSel ? ' is-selected' : ''}"${ba.style ? ` style="${ba.style}"` : ''} draggable="true" data-s="${s}" data-c="${c}" data-b="${i}">` +
            `<div class="pbe-tools"><span class="pbe-tag"><i class="fas ${BLOCKS[b.type].icon}"></i> ${BLOCKS[b.type].label}</span>` +
            '<button type="button" data-act="block-up" title="Move up"><i class="fas fa-arrow-up"></i></button>' +
            '<button type="button" data-act="block-down" title="Move down"><i class="fas fa-arrow-down"></i></button>' +
            '<button type="button" data-act="block-dup" title="Duplicate"><i class="fas fa-clone"></i></button>' +
            '<button type="button" data-act="block-del" title="Delete"><i class="fas fa-trash"></i></button></div>' +
            renderBlockInner(b, true) + '</div>';
    }

    function renderCanvas() {
        frame.dataset.device = device;
        frame.dataset.layout = doc.page.layout;
        root.classList.toggle('is-preview', previewMode);

        if (previewMode) {
            canvas.innerHTML = renderOutput();
            return;
        }

        if (!doc.sections.length) {
            canvas.innerHTML = '<div class="pbe-empty"><h3>Start designing this post</h3>' +
                '<p>Pick a starting layout, or drag a widget from the left onto this page.</p>' +
                '<div class="pbe-starters">' +
                Object.entries(STARTERS).map(([k, st]) => `<button type="button" data-starter="${k}"><i class="fas ${st.icon}"></i><strong>${esc(st.label)}</strong><small>${esc(st.hint)}</small></button>`).join('') +
                '</div><div class="pbe-newsection" data-drop-new="1"><i class="fas fa-plus"></i> Drop a widget here</div></div>';
            return;
        }

        let html = '<div class="pb-doc">';
        doc.sections.forEach((s, si) => {
            const a = sectionAttrs(s);
            const selS = selected && selected.type === 'section' && selected.s === si;
            html += `<section class="${a.cls} pbe-section${selS ? ' is-selected' : ''}"${a.style ? ` style="${a.style}"` : ''} data-s="${si}">` +
                '<div class="pbe-section-tools">' +
                '<button type="button" data-act="section-select" title="Section settings"><i class="fas fa-table-columns"></i> Section</button>' +
                '<button type="button" data-act="section-up" title="Move up"><i class="fas fa-arrow-up"></i></button>' +
                '<button type="button" data-act="section-down" title="Move down"><i class="fas fa-arrow-down"></i></button>' +
                '<button type="button" data-act="section-dup" title="Duplicate"><i class="fas fa-clone"></i></button>' +
                '<button type="button" data-act="section-del" title="Delete"><i class="fas fa-trash"></i></button></div>' +
                `<div class="pb-row" style="${a.rowStyle}">`;
            s.columns.forEach((c, ci) => {
                const cs = columnStyle(c);
                const selC = selected && selected.type === 'column' && selected.s === si && selected.c === ci;
                html += `<div class="pb-col pbe-col${selC ? ' is-selected' : ''}${c.blocks.length ? '' : ' is-empty'}"${cs ? ` style="${cs}"` : ''} data-s="${si}" data-c="${ci}">` +
                    (s.columns.length > 1 ? '<button type="button" class="pbe-col-tag" data-act="column-select" title="Column settings"><i class="fas fa-grip-lines-vertical"></i></button>' : '') +
                    c.blocks.map((b, bi) => blockEditorHtml(b, si, ci, bi)).join('') +
                    (c.blocks.length ? '' : '<div class="pbe-col-empty"><i class="fas fa-plus"></i> Drag a widget here, or select this column and click a widget</div>') +
                    '</div>';
            });
            html += '</div></section>';
        });
        html += '</div><div class="pbe-add-section">' +
            Object.keys(PRESETS).map((p) => `<button type="button" data-add-section="${p}" title="Add ${PRESETS[p].length}-column section">${presetIcon(p)}</button>`).join('') +
            '<span>Add a section</span></div>' +
            '<div class="pbe-newsection" data-drop-new="1"><i class="fas fa-plus"></i> Drop a widget here to start a new section</div>';
        canvas.innerHTML = html;
    }

    function presetIcon(p) {
        return '<span class="pbe-preset">' + PRESETS[p].map((n) => `<i style="flex:${n}"></i>`).join('') + '</span>';
    }

    /** Re-renders only the selected block, so videos elsewhere don't reload while typing. */
    function refreshSelectedBlock() {
        if (previewMode || !selected || selected.type !== 'block') return renderCanvas();
        const el = canvas.querySelector(`.pbe-block[data-s="${selected.s}"][data-c="${selected.c}"][data-b="${selected.b}"]`);
        const b = target(selected);
        if (!el || !b) return renderCanvas();
        const tmp = document.createElement('div');
        tmp.innerHTML = blockEditorHtml(b, selected.s, selected.c, selected.b);
        el.replaceWith(tmp.firstElementChild);
    }

    function changed() {
        refreshSelectedBlock();
        commitSoon();
    }

    function renderAll() {
        renderCanvas();
        renderPanel();
    }

    /* ------------------------------------------------------------------ */
    /* Starter layouts                                                     */
    /* ------------------------------------------------------------------ */

    const STARTERS = {
        blank: {
            label: 'Blank', icon: 'fa-file', hint: 'One column of text',
            build: () => [newSection('100', [[newBlock('text')]])],
        },
        story: {
            label: 'Photo story', icon: 'fa-camera', hint: 'Image, text and a gallery',
            build: () => [
                newSection('100', [[newBlock('image', { caption: 'Add a caption' }), newBlock('text')]]),
                newSection('50-50', [[newBlock('heading', { level: 'h3', text: 'What happened' }), newBlock('text')], [newBlock('image')]]),
                newSection('100', [[newBlock('heading', { level: 'h3', text: 'Moments from the day' }), newBlock('gallery')]]),
            ],
        },
        video: {
            label: 'Video feature', icon: 'fa-circle-play', hint: 'Video with a call to action',
            build: () => [
                newSection('100', [[newBlock('video'), newBlock('text')]]),
                newSection('100', [[newBlock('quote')]]),
                Object.assign(newSection('100', [[newBlock('heading', { level: 'h3', text: 'Get involved', align: 'center' }), newBlock('button', { align: 'center' })]]), { bg: '#fff7ed', padY: 32, padX: 24, radius: 18 }),
            ],
        },
        report: {
            label: 'Report / event', icon: 'fa-file-lines', hint: 'Text beside a highlights box',
            build: () => [
                newSection('66-33', [
                    [newBlock('heading', { text: 'Overview' }), newBlock('text')],
                    [newBlock('heading', { level: 'h4', text: 'Highlights' }), newBlock('text', { html: '<ul><li>First highlight</li><li>Second highlight</li></ul>' }), newBlock('file')],
                ]),
            ],
        },
    };

    /* ------------------------------------------------------------------ */
    /* Selection and structure changes                                     */
    /* ------------------------------------------------------------------ */

    function target(sel) {
        if (!sel) return null;
        const s = doc.sections[sel.s];
        if (!s) return null;
        if (sel.type === 'section') return s;
        const c = s.columns[sel.c];
        if (!c) return null;
        if (sel.type === 'column') return c;
        return c.blocks[sel.b] || null;
    }

    function select(sel) {
        selected = sel;
        renderAll();
    }

    function columnFor(sel) {
        // Where a clicked widget goes: the selected column/block, else the last column.
        if (sel && sel.type !== 'section' && target(sel)) {
            return { s: sel.s, c: sel.c, index: sel.type === 'block' ? sel.b + 1 : target({ type: 'column', s: sel.s, c: sel.c }).blocks.length };
        }
        if (sel && sel.type === 'section' && target(sel)) {
            const cols = doc.sections[sel.s].columns;
            return { s: sel.s, c: 0, index: cols[0].blocks.length };
        }
        if (!doc.sections.length) return null;
        const s = doc.sections.length - 1;
        const c = doc.sections[s].columns.length - 1;
        return { s, c, index: doc.sections[s].columns[c].blocks.length };
    }

    function addBlock(type, where) {
        const block = newBlock(type);
        if (!where) {
            doc.sections.push(newSection('100', [[block]]));
            where = { s: doc.sections.length - 1, c: 0, index: 0 };
        } else {
            doc.sections[where.s].columns[where.c].blocks.splice(where.index, 0, block);
        }
        commit();
        select({ type: 'block', s: where.s, c: where.c, b: where.index });
    }

    function moveBlock(from, to) {
        const src = doc.sections[from.s].columns[from.c].blocks;
        const [block] = src.splice(from.b, 1);
        let index = to.index;
        if (from.s === to.s && from.c === to.c && from.b < index) index -= 1;
        const dest = doc.sections[to.s].columns[to.c].blocks;
        index = Math.max(0, Math.min(index, dest.length));
        dest.splice(index, 0, block);
        commit();
        select({ type: 'block', s: to.s, c: to.c, b: index });
    }

    function setPreset(s, preset) {
        const sec = doc.sections[s];
        const count = PRESETS[preset].length;
        if (sec.columns.length > count) {
            const extra = sec.columns.splice(count);
            extra.forEach((c) => sec.columns[count - 1].blocks.push(...c.blocks));
        }
        while (sec.columns.length < count) sec.columns.push(newColumn());
        sec.preset = preset;
        commit();
        renderAll();
    }

    function handleAction(act, el) {
        const s = +el.dataset.s;
        const c = +el.dataset.c;
        const b = +el.dataset.b;
        const secs = doc.sections;
        switch (act) {
            case 'section-select': return select({ type: 'section', s });
            case 'column-select': return select({ type: 'column', s, c });
            case 'section-up':
            case 'section-down': {
                const to = act === 'section-up' ? s - 1 : s + 1;
                if (to < 0 || to >= secs.length) return;
                [secs[s], secs[to]] = [secs[to], secs[s]];
                commit();
                return select({ type: 'section', s: to });
            }
            case 'section-dup': {
                const copy = clone(secs[s]);
                copy.id = uid('s');
                copy.columns.forEach((col) => { col.id = uid('c'); col.blocks.forEach((bl) => { bl.id = uid('b'); }); });
                secs.splice(s + 1, 0, copy);
                commit();
                return select({ type: 'section', s: s + 1 });
            }
            case 'section-del':
                if (!confirm('Delete this section and everything in it?')) return;
                secs.splice(s, 1);
                commit();
                return select(null);
            case 'block-up':
            case 'block-down': {
                const list = secs[s].columns[c].blocks;
                const to = act === 'block-up' ? b - 1 : b + 1;
                if (to < 0 || to >= list.length) return;
                [list[b], list[to]] = [list[to], list[b]];
                commit();
                return select({ type: 'block', s, c, b: to });
            }
            case 'block-dup': {
                const list = secs[s].columns[c].blocks;
                list.splice(b + 1, 0, { ...clone(list[b]), id: uid('b') });
                commit();
                return select({ type: 'block', s, c, b: b + 1 });
            }
            case 'block-del':
                secs[s].columns[c].blocks.splice(b, 1);
                commit();
                return select(null);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Canvas events: select, toolbar actions, drag and drop               */
    /* ------------------------------------------------------------------ */

    canvas.addEventListener('click', (e) => {
        if (previewMode) return;
        const starter = e.target.closest('[data-starter]');
        if (starter) {
            doc.sections = STARTERS[starter.dataset.starter].build();
            commit();
            return select(null);
        }
        const add = e.target.closest('[data-add-section]');
        if (add) {
            doc.sections.push(newSection(add.dataset.addSection));
            commit();
            return select({ type: 'section', s: doc.sections.length - 1 });
        }
        const actBtn = e.target.closest('[data-act]');
        if (actBtn) {
            e.preventDefault();
            const host = actBtn.closest('[data-b]') || actBtn.closest('[data-c]') || actBtn.closest('[data-s]');
            return handleAction(actBtn.dataset.act, host);
        }
        // Links inside the canvas should select, not navigate.
        if (e.target.closest('a')) e.preventDefault();
        const blockEl = e.target.closest('.pbe-block');
        if (blockEl) return select({ type: 'block', s: +blockEl.dataset.s, c: +blockEl.dataset.c, b: +blockEl.dataset.b });
        const colEl = e.target.closest('.pbe-col');
        if (colEl) return select({ type: 'column', s: +colEl.dataset.s, c: +colEl.dataset.c });
        const secEl = e.target.closest('.pbe-section');
        if (secEl) return select({ type: 'section', s: +secEl.dataset.s });
        select(null);
    });

    let dragData = null;
    const dropLine = document.createElement('div');
    dropLine.className = 'pbe-drop-line';

    root.querySelectorAll('[data-widget]').forEach((tile) => {
        tile.addEventListener('dragstart', (e) => {
            dragData = { kind: 'new', type: tile.dataset.widget };
            e.dataTransfer.effectAllowed = 'copy';
            e.dataTransfer.setData('text/plain', tile.dataset.widget);
        });
        tile.addEventListener('dragend', clearDrop);
        tile.addEventListener('click', () => {
            if (previewMode) setPreview(false);
            addBlock(tile.dataset.widget, columnFor(selected));
        });
    });

    canvas.addEventListener('dragstart', (e) => {
        const blockEl = e.target.closest && e.target.closest('.pbe-block');
        if (!blockEl) return;
        dragData = { kind: 'move', s: +blockEl.dataset.s, c: +blockEl.dataset.c, b: +blockEl.dataset.b };
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', 'block');
        requestAnimationFrame(() => blockEl.classList.add('is-dragging'));
    });

    canvas.addEventListener('dragend', clearDrop);

    function dropTarget(e) {
        const newZone = e.target.closest('[data-drop-new]');
        if (newZone) return { zone: newZone, newSection: true };
        const col = e.target.closest('.pbe-col');
        if (!col) return null;
        const blocks = [...col.querySelectorAll(':scope > .pbe-block')];
        let index = blocks.length;
        for (let i = 0; i < blocks.length; i++) {
            const r = blocks[i].getBoundingClientRect();
            if (e.clientY < r.top + r.height / 2) { index = i; break; }
        }
        return { col, s: +col.dataset.s, c: +col.dataset.c, index, before: blocks[index] || null };
    }

    canvas.addEventListener('dragover', (e) => {
        if (!dragData) return;
        const t = dropTarget(e);
        if (!t) return;
        e.preventDefault();
        canvas.querySelectorAll('.is-drop').forEach((n) => n.classList.remove('is-drop'));
        if (t.newSection) {
            t.zone.classList.add('is-drop');
            dropLine.remove();
        } else if (t.before) {
            t.col.insertBefore(dropLine, t.before);
        } else {
            t.col.appendChild(dropLine);
        }
    });

    canvas.addEventListener('drop', (e) => {
        if (!dragData) return;
        const t = dropTarget(e);
        e.preventDefault();
        const data = dragData;
        clearDrop();
        if (!t) return;
        if (t.newSection) {
            if (data.kind === 'new') return addBlock(data.type, null);
            const [block] = doc.sections[data.s].columns[data.c].blocks.splice(data.b, 1);
            doc.sections.push(newSection('100', [[block]]));
            commit();
            return select({ type: 'block', s: doc.sections.length - 1, c: 0, b: 0 });
        }
        if (data.kind === 'new') return addBlock(data.type, { s: t.s, c: t.c, index: t.index });
        moveBlock(data, { s: t.s, c: t.c, index: t.index });
    });

    function clearDrop() {
        dragData = null;
        dropLine.remove();
        canvas.querySelectorAll('.is-drop, .is-dragging').forEach((n) => n.classList.remove('is-drop', 'is-dragging'));
    }

    /* ------------------------------------------------------------------ */
    /* Settings panel                                                      */
    /* ------------------------------------------------------------------ */

    function h(tag, attrs, ...children) {
        const el = document.createElement(tag);
        Object.entries(attrs || {}).forEach(([k, v]) => {
            if (k === 'class') el.className = v;
            else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
            else if (v === true) el.setAttribute(k, '');
            else if (v !== false && v != null) el.setAttribute(k, v);
        });
        children.flat().forEach((ch) => {
            if (ch == null || ch === false) return;
            el.appendChild(typeof ch === 'string' ? document.createTextNode(ch) : ch);
        });
        return el;
    }

    function field(label, control, help) {
        return h('div', { class: 'pbe-field' }, h('label', {}, label), control, help ? h('small', {}, help) : null);
    }

    function group(title, ...fields) {
        return h('div', { class: 'pbe-group' }, h('div', { class: 'pbe-group-title' }, title), ...fields);
    }

    function textInput(obj, key, opts = {}) {
        const el = h(opts.multiline ? 'textarea' : 'input', {
            type: opts.multiline ? null : (opts.type || 'text'),
            rows: opts.multiline ? (opts.rows || 3) : null,
            placeholder: opts.placeholder || '',
            class: opts.mono ? 'pbe-mono' : null,
        });
        el.value = obj[key] ?? '';
        el.addEventListener('input', () => { obj[key] = el.value; (opts.onChange || changed)(); });
        return el;
    }

    function rangeInput(obj, key, min, max, step = 1, unit = 'px') {
        const out = h('span', { class: 'pbe-range-val' }, (obj[key] ?? 0) + unit);
        const el = h('input', { type: 'range', min, max, step });
        el.value = obj[key] ?? 0;
        el.addEventListener('input', () => {
            obj[key] = +el.value;
            out.textContent = el.value + unit;
            (selected && selected.type === 'block' ? changed : () => { renderCanvas(); commitSoon(); })();
        });
        return h('div', { class: 'pbe-range' }, el, out);
    }

    function selectInput(obj, key, options, onChange) {
        const el = h('select', {}, ...Object.entries(options).map(([v, l]) => h('option', { value: v }, l)));
        el.value = obj[key];
        el.addEventListener('change', () => {
            obj[key] = el.value;
            if (onChange) onChange();
            else if (selected && selected.type === 'block') changed();
            else { renderCanvas(); commit(); }
        });
        return el;
    }

    function checkbox(obj, key, label, onChange) {
        const el = h('input', { type: 'checkbox' });
        el.checked = !!obj[key];
        el.addEventListener('change', () => {
            obj[key] = el.checked;
            if (onChange) onChange();
            else if (selected && selected.type === 'block') { refreshSelectedBlock(); commit(); }
            else { renderCanvas(); commit(); }
        });
        return h('label', { class: 'pbe-check' }, el, ' ' + label);
    }

    function colorInput(obj, key, structural) {
        const picker = h('input', { type: 'color' });
        const text = h('input', { type: 'text', placeholder: 'none' });
        const sync = () => {
            const v = obj[key] || '';
            text.value = v;
            picker.value = /^#[0-9a-f]{6}$/i.test(v) ? v : '#ffffff';
        };
        const apply = () => (structural ? (renderCanvas(), commitSoon()) : changed());
        picker.addEventListener('input', () => { obj[key] = picker.value; text.value = picker.value; apply(); });
        text.addEventListener('input', () => { obj[key] = text.value.trim(); if (/^#[0-9a-f]{6}$/i.test(text.value)) picker.value = text.value; apply(); });
        const clear = h('button', { type: 'button', title: 'Clear', onclick: () => { obj[key] = ''; sync(); apply(); } }, h('i', { class: 'fas fa-xmark' }));
        sync();
        return h('div', { class: 'pbe-color' }, picker, text, clear);
    }

    function alignInput(obj) {
        const wrap = h('div', { class: 'pbe-segment' });
        ['left', 'center', 'right'].forEach((a) => {
            const btn = h('button', { type: 'button', class: obj.align === a ? 'active' : '', title: a },
                h('i', { class: 'fas fa-align-' + a }));
            btn.addEventListener('click', () => {
                obj.align = a;
                wrap.querySelectorAll('button').forEach((n) => n.classList.toggle('active', n === btn));
                refreshSelectedBlock();
                commit();
            });
            wrap.appendChild(btn);
        });
        return wrap;
    }

    /** Upload button + URL box for a media field. */
    function mediaInput(obj, key, kind, opts = {}) {
        const limits = (config.media || {})[kind] || {};
        const accept = (limits.extensions || []).map((x) => '.' + x).join(',');
        const file = h('input', { type: 'file', accept, hidden: true, multiple: opts.multiple || false });
        const url = h('input', { type: 'text', placeholder: kind === 'image' ? 'or paste an image URL' : 'or paste a file URL' });
        url.value = opts.multiple ? '' : (obj[key] || '');
        url.addEventListener('input', () => { obj[key] = url.value.trim(); (opts.onChange || changed)(); });
        const status = h('div', { class: 'pbe-upload-status' });
        const btn = h('button', { type: 'button', class: 'btn btn-sm', onclick: () => file.click() },
            h('i', { class: 'fas fa-upload' }), opts.multiple ? ' Upload images' : ' Upload');

        file.addEventListener('change', async () => {
            const files = [...file.files];
            file.value = '';
            for (const f of files) {
                try {
                    const res = await uploadMedia(f, kind, (pct) => {
                        status.innerHTML = `<div class="pbe-progress"><i style="width:${pct}%"></i></div><span>Uploading ${esc(f.name)} - ${pct}%</span>`;
                    });
                    status.textContent = '';
                    if (opts.onUploaded) opts.onUploaded(res);
                    else {
                        obj[key] = res.url;
                        url.value = res.url;
                        (opts.onChange || changed)();
                        commit();
                    }
                } catch (err) {
                    status.innerHTML = `<span class="pbe-error"><i class="fas fa-circle-exclamation"></i> ${esc(err.message)}</span>`;
                }
            }
        });

        const preview = (!opts.multiple && kind === 'image' && obj[key]) ? h('img', { class: 'pbe-thumb', src: safeUrl(obj[key]), alt: '' }) : null;
        const hint = limits.max ? `${(limits.extensions || []).join(', ').toUpperCase()} - up to ${humanBytes(limits.max)}` : '';
        return h('div', { class: 'pbe-media' }, preview, h('div', { class: 'pbe-media-row' }, btn, opts.multiple ? null : url), file, status, hint ? h('small', {}, hint) : null);
    }

    function uploadMedia(file, kind, onProgress) {
        const limits = (config.media || {})[kind] || {};
        if (limits.max && file.size > limits.max) {
            const extra = kind === 'video' ? ' For longer videos, upload to YouTube or Vimeo and paste the link instead.' : '';
            return Promise.reject(new Error(`${file.name} is ${humanBytes(file.size)}; the limit is ${humanBytes(limits.max)}.${extra}`));
        }
        return new Promise((resolve, reject) => {
            const data = new FormData();
            data.append('file', file);
            data.append('kind', kind);
            data.append('csrf_token', config.csrf || '');
            const xhr = new XMLHttpRequest();
            xhr.open('POST', config.uploadUrl);
            xhr.upload.addEventListener('progress', (e) => {
                if (e.lengthComputable && onProgress) onProgress(Math.round((e.loaded / e.total) * 100));
            });
            xhr.addEventListener('load', () => {
                let res = null;
                try { res = JSON.parse(xhr.responseText); } catch (err) { /* handled below */ }
                if (res && res.success) resolve(res);
                else reject(new Error((res && res.message) || 'Upload failed (server error ' + xhr.status + ').'));
            });
            xhr.addEventListener('error', () => reject(new Error('Upload failed. Check your connection and try again.')));
            xhr.send(data);
        });
    }

    function richText(obj, key) {
        const area = h('div', { class: 'pbe-rich', contenteditable: 'true' });
        area.innerHTML = obj[key] || '';
        const sync = () => { obj[key] = area.innerHTML; changed(); };
        area.addEventListener('input', sync);
        area.addEventListener('paste', (e) => {
            // Paste as clean paragraphs so text from Word or web pages doesn't bring its styling.
            e.preventDefault();
            const text = (e.clipboardData || window.clipboardData).getData('text/plain');
            const html = text.split(/\n{2,}/).map((p) => esc(p).replace(/\n/g, '<br>')).join('</p><p>');
            document.execCommand('insertHTML', false, text.includes('\n') ? '<p>' + html + '</p>' : esc(text));
        });
        const cmd = (c, v) => () => { area.focus(); document.execCommand(c, false, v); sync(); };
        const tool = (icon, title, fn) => h('button', { type: 'button', title, onmousedown: (e) => e.preventDefault(), onclick: fn }, h('i', { class: 'fas ' + icon }));
        const bar = h('div', { class: 'pbe-rich-bar' },
            tool('fa-bold', 'Bold', cmd('bold')),
            tool('fa-italic', 'Italic', cmd('italic')),
            tool('fa-underline', 'Underline', cmd('underline')),
            tool('fa-list-ul', 'Bulleted list', cmd('insertUnorderedList')),
            tool('fa-list-ol', 'Numbered list', cmd('insertOrderedList')),
            tool('fa-paragraph', 'Paragraph', cmd('formatBlock', 'P')),
            tool('fa-heading', 'Subheading', cmd('formatBlock', 'H3')),
            tool('fa-link', 'Add link', () => {
                const url = safeUrl(prompt('Link address (https://...)') || '');
                if (url) cmd('createLink', url)();
            }),
            tool('fa-link-slash', 'Remove link', cmd('unlink')),
            tool('fa-text-slash', 'Clear formatting', cmd('removeFormat')));
        return h('div', { class: 'pbe-rich-wrap' }, bar, area);
    }

    function styleGroup(o) {
        return group('Style',
            field('Alignment', alignInput(o)),
            field('Background', colorInput(o, 'bg')),
            field('Padding', rangeInput(o, 'pad', 0, 80)),
            field('Rounded corners', rangeInput(o, 'radius', 0, 40)),
            field('Visibility', h('div', {}, checkbox(o, 'hideMobile', 'Hide on phones'), checkbox(o, 'hideDesktop', 'Hide on larger screens'))));
    }

    function blockFields(b) {
        const rerenderPanel = () => { refreshSelectedBlock(); commit(); renderPanel(); };
        switch (b.type) {
            case 'heading':
                return [group('Content',
                    field('Text', textInput(b, 'text', { multiline: true, rows: 2 })),
                    field('Level', selectInput(b, 'level', { h1: 'Title (H1)', h2: 'Heading (H2)', h3: 'Subheading (H3)', h4: 'Small label (H4)' }), 'H2 and H3 headings appear in the "In this article" list.'),
                    field('Size', rangeInput(b, 'size', 0, 72), '0 keeps the default size.'),
                    field('Colour', colorInput(b, 'color')))];
            case 'text':
                return [group('Content',
                    field('Text', richText(b, 'html')),
                    field('Font size', rangeInput(b, 'size', 0, 32), '0 keeps the default size.'),
                    field('Colour', colorInput(b, 'color')))];
            case 'image':
                return [group('Image',
                    field('Image', mediaInput(b, 'src', 'image', { onChange: () => { changed(); } , onUploaded: (r) => { b.src = r.url; rerenderPanel(); } })),
                    field('Alt text', textInput(b, 'alt', { placeholder: 'Describe the image for screen readers' })),
                    field('Caption', textInput(b, 'caption')),
                    field('Link', textInput(b, 'link', { placeholder: 'https://' })),
                    field('Width', rangeInput(b, 'width', 10, 100, 5, '%')),
                    field('Image corners', rangeInput(b, 'imgRadius', 0, 40)))];
            case 'gallery': {
                const list = h('div', { class: 'pbe-gallery-list' });
                (b.images || []).forEach((img, i) => {
                    const alt = h('input', { type: 'text', placeholder: 'Alt text' });
                    alt.value = img.alt || '';
                    alt.addEventListener('input', () => { img.alt = alt.value; changed(); });
                    list.appendChild(h('div', { class: 'pbe-gallery-item' },
                        h('img', { src: safeUrl(img.src), alt: '' }), alt,
                        h('button', { type: 'button', title: 'Move up', onclick: () => { if (i > 0) { [b.images[i - 1], b.images[i]] = [b.images[i], b.images[i - 1]]; rerenderPanel(); } } }, h('i', { class: 'fas fa-arrow-up' })),
                        h('button', { type: 'button', title: 'Remove', onclick: () => { b.images.splice(i, 1); rerenderPanel(); } }, h('i', { class: 'fas fa-trash' }))));
                });
                return [group('Images',
                    list,
                    mediaInput(b, 'images', 'image', { multiple: true, onUploaded: (r) => { b.images.push({ src: r.url, alt: '' }); rerenderPanel(); } })),
                group('Layout',
                    field('Columns', rangeInput(b, 'cols', 1, 6, 1, '')),
                    field('Spacing', rangeInput(b, 'gap', 0, 40)),
                    field('Shape', selectInput(b, 'ratio', { '1 / 1': 'Square', '4 / 3': 'Landscape 4:3', '16 / 9': 'Wide 16:9', '3 / 4': 'Portrait 3:4', auto: 'Original shape' })),
                    field('Image corners', rangeInput(b, 'imgRadius', 0, 40)))];
            }
            case 'video':
                return [group('Video',
                    field('Source', selectInput(b, 'source', { url: 'YouTube / Vimeo link', upload: 'Upload a video file' }, rerenderPanel)),
                    b.source === 'url'
                        ? field('Video link', textInput(b, 'url', { placeholder: 'https://www.youtube.com/watch?v=...' }), 'Best for long videos: it loads fast and costs no server space.')
                        : field('Video file', mediaInput(b, 'src', 'video', { onUploaded: (r) => { b.src = r.url; rerenderPanel(); } })),
                    b.source === 'upload' ? field('Cover image', mediaInput(b, 'poster', 'image', { onUploaded: (r) => { b.poster = r.url; rerenderPanel(); } })) : null,
                    field('Shape', selectInput(b, 'ratio', { '16 / 9': 'Wide 16:9', '4 / 3': 'Standard 4:3', '1 / 1': 'Square', '9 / 16': 'Vertical 9:16' })),
                    field('Playback', h('div', {}, checkbox(b, 'autoplay', 'Autoplay (muted)'), checkbox(b, 'loop', 'Loop'))),
                    field('Caption', textInput(b, 'caption')),
                    field('Corners', rangeInput(b, 'imgRadius', 0, 40)))];
            case 'audio':
                return [group('Audio',
                    field('Title', textInput(b, 'title', { placeholder: 'e.g. Interview with a graduate' })),
                    field('Audio file', mediaInput(b, 'src', 'audio', { onUploaded: (r) => { b.src = r.url; if (!b.title) b.title = r.original_name.replace(/\.[^.]+$/, ''); rerenderPanel(); } })))];
            case 'button':
                return [group('Button',
                    field('Text', textInput(b, 'text')),
                    field('Link', textInput(b, 'url', { placeholder: 'https://' })),
                    checkbox(b, 'newTab', 'Open in a new tab'),
                    field('Button colour', colorInput(b, 'btnBg')),
                    field('Text colour', colorInput(b, 'btnColor')),
                    field('Roundness', rangeInput(b, 'btnRadius', 0, 40)))];
            case 'quote':
                return [group('Quote',
                    field('Quote', textInput(b, 'text', { multiline: true, rows: 4 })),
                    field('Who said it', textInput(b, 'cite', { placeholder: 'Name, role' })),
                    field('Accent colour', colorInput(b, 'accent')))];
            case 'file':
                return [group('Download',
                    field('File', mediaInput(b, 'src', 'file', { onUploaded: (r) => { b.src = r.url; if (!b.label) b.label = r.original_name; rerenderPanel(); } })),
                    field('Label', textInput(b, 'label', { placeholder: 'e.g. Full report (PDF)' })),
                    field('Note', textInput(b, 'note', { placeholder: 'e.g. 2.4 MB, 32 pages' })))];
            case 'divider':
                return [group('Divider',
                    field('Colour', colorInput(b, 'line')),
                    field('Thickness', rangeInput(b, 'thickness', 1, 12)),
                    field('Width', rangeInput(b, 'width', 5, 100, 5, '%')))];
            case 'spacer':
                return [group('Spacer', field('Height', rangeInput(b, 'height', 4, 200)))];
            case 'html':
                return [group('Custom HTML',
                    field('HTML or embed code', textInput(b, 'html', { multiline: true, rows: 10, mono: true }), 'Paste embed codes (maps, forms, social posts). Only paste code from sources you trust.'))];
        }
        return [];
    }

    function renderPanel() {
        panel.innerHTML = '';
        const t = target(selected);
        if (!t) {
            panelTitle.textContent = 'Page';
            panel.append(
                group('Page layout',
                    field('Layout', selectInput(doc.page, 'layout', { article: 'Article (with sidebar)', wide: 'Wide (no sidebar)' }, () => { renderCanvas(); commit(); }),
                        'Wide gives multi-column sections more room; the "In this article" sidebar is hidden.')),
                h('div', { class: 'pbe-tip' },
                    h('strong', {}, 'How to design'),
                    h('ul', {},
                        h('li', {}, 'Drag a widget from the left onto the page, or click it to add it after the selected block.'),
                        h('li', {}, 'Click any block, column or section to change it here.'),
                        h('li', {}, 'Drag blocks to move them, also between columns.'),
                        h('li', {}, 'Use the phone button above the page to check the mobile layout.'))));
            return;
        }

        if (selected.type === 'section') {
            panelTitle.textContent = 'Section';
            const presets = h('div', { class: 'pbe-presets' }, ...Object.keys(PRESETS).map((p) => {
                const btn = h('button', { type: 'button', class: t.preset === p ? 'active' : '', title: p.replace(/-/g, ' / ') + '%' });
                btn.innerHTML = presetIcon(p);
                btn.addEventListener('click', () => setPreset(selected.s, p));
                return btn;
            }));
            panel.append(
                group('Columns',
                    presets,
                    field('Space between columns', rangeInput(t, 'gap', 0, 80)),
                    field('Vertical alignment', selectInput(t, 'valign', { start: 'Top', center: 'Middle', end: 'Bottom', stretch: 'Stretch' }))),
                group('Background',
                    field('Colour', colorInput(t, 'bg', true)),
                    field('Image', mediaInput(t, 'bgImage', 'image', { onChange: () => { renderCanvas(); commitSoon(); }, onUploaded: (r) => { t.bgImage = r.url; renderAll(); commit(); } })),
                    field('Image overlay', colorInput(t, 'overlay', true), 'e.g. rgba(0,0,0,.5) to darken the image behind text.'),
                    field('Text colour', colorInput(t, 'color', true))),
                group('Spacing',
                    field('Padding top & bottom', rangeInput(t, 'padY', 0, 160)),
                    field('Padding left & right', rangeInput(t, 'padX', 0, 120)),
                    field('Rounded corners', rangeInput(t, 'radius', 0, 40))),
                group('Visibility', checkbox(t, 'hideMobile', 'Hide on phones'), checkbox(t, 'hideDesktop', 'Hide on larger screens')));
            return;
        }

        if (selected.type === 'column') {
            panelTitle.textContent = 'Column';
            panel.append(group('Column',
                field('Background', colorInput(t, 'bg', true)),
                field('Padding', rangeInput(t, 'pad', 0, 80)),
                field('Rounded corners', rangeInput(t, 'radius', 0, 40))),
            h('button', { type: 'button', class: 'btn btn-sm', onclick: () => select({ type: 'section', s: selected.s }) }, h('i', { class: 'fas fa-table-columns' }), ' Section settings'));
            return;
        }

        panelTitle.textContent = BLOCKS[t.type].label;
        panel.append(...blockFields(t).filter(Boolean), styleGroup(t));
    }

    /* ------------------------------------------------------------------ */
    /* Toolbar: device, preview, undo, fullscreen                          */
    /* ------------------------------------------------------------------ */

    function setPreview(on) {
        previewMode = on;
        root.querySelector('[data-pb="preview"]').classList.toggle('active', on);
        renderCanvas();
    }

    root.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-pb]');
        if (!btn) return;
        const act = btn.dataset.pb;
        if (act === 'undo') step(-1);
        if (act === 'redo') step(1);
        if (act === 'preview') setPreview(!previewMode);
        if (act === 'fullscreen') {
            root.classList.toggle('is-fullscreen');
            document.body.classList.toggle('pbe-lock', root.classList.contains('is-fullscreen'));
        }
        if (act.startsWith('device-')) {
            device = act.slice(7);
            root.querySelectorAll('[data-pb^="device-"]').forEach((n) => n.classList.toggle('active', n === btn));
            renderCanvas();
        }
    });

    document.addEventListener('keydown', (e) => {
        const typing = e.target.closest && e.target.closest('input, textarea, select, [contenteditable="true"]');
        if (typing) return;
        const mod = e.ctrlKey || e.metaKey;
        if (mod && e.key.toLowerCase() === 'z' && !e.shiftKey) { e.preventDefault(); step(-1); }
        else if (mod && (e.key.toLowerCase() === 'y' || (e.key.toLowerCase() === 'z' && e.shiftKey))) { e.preventDefault(); step(1); }
        else if ((e.key === 'Delete' || e.key === 'Backspace') && selected && selected.type === 'block') {
            e.preventDefault();
            handleAction('block-del', { dataset: { s: selected.s, c: selected.c, b: selected.b } });
        } else if (e.key === 'Escape' && root.classList.contains('is-fullscreen')) {
            root.classList.remove('is-fullscreen');
            document.body.classList.remove('pbe-lock');
        }
    });

    /* ------------------------------------------------------------------ */
    /* Saving                                                              */
    /* ------------------------------------------------------------------ */

    form.addEventListener('submit', (e) => {
        commit();
        const hasContent = doc.sections.some((s) => s.columns.some((c) => c.blocks.length));
        if (!hasContent) {
            e.preventDefault();
            alert('Add at least one block to the post before saving.');
            return;
        }
        document.getElementById('builderJson').value = JSON.stringify(doc);
        document.getElementById('postContent').value = renderOutput();
        dirty = false;
    });

    form.addEventListener('input', (e) => {
        if (!root.contains(e.target)) dirty = true;
    });

    window.addEventListener('beforeunload', (e) => {
        if (dirty) { e.preventDefault(); e.returnValue = ''; }
    });

    renderAll();
    updateHistoryButtons();
})();
