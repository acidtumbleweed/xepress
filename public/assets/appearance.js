// xepress admin: Appearance (customize, layout, theme editor). Plain JavaScript, no build step. Uses admin.js's picker.
(function () {
    'use strict';

    var xp = window.xepress || { openPicker: function () {}, escape: function (t) { return String(t); } };
    var esc = xp.escape;
    var dirty = false;
    window.addEventListener('beforeunload', function (event) {
        if (dirty) { event.preventDefault(); event.returnValue = ''; }
    });

    var status = function (form, text, kind) {
        var el = form.querySelector('[data-live-status]');
        if (!el) return;
        el.textContent = text;
        el.classList.toggle('is-success', kind === 'ok');
        el.classList.toggle('is-danger', kind === 'error');
    };

    // region Preview frame

    var frame = document.querySelector('[data-preview-frame]');
    var reloadPreview = function () {
        if (!frame) return;
        try { frame.contentWindow.location.reload(); } catch (e) { frame.src = frame.src; }
    };
    document.querySelectorAll('[data-preview-sizes] button').forEach(function (button, i, all) {
        button.addEventListener('click', function () {
            all.forEach(function (b) { b.classList.toggle('is-selected', b === button); b.classList.toggle('is-link', b === button); });
            frame.style.width = button.dataset.width;
        });
    });

    // endregion

    // region Setting inputs: colour, font, range, image

    var wireInputs = function (root) {
        root.querySelectorAll('[data-color-field]').forEach(function (box) {
            var picker = box.querySelector('[data-color-picker]');
            var text = box.querySelector('[data-color-text]');
            picker.addEventListener('input', function () { text.value = picker.value; text.dispatchEvent(new Event('input', { bubbles: true })); });
            text.addEventListener('input', function () { if (/^#[0-9a-f]{6}$/i.test(text.value)) picker.value = text.value; });
        });
        root.querySelectorAll('[data-font-select]').forEach(function (select) {
            var sample = select.closest('.control').querySelector('[data-font-sample]');
            var show = function () { if (sample) sample.style.fontFamily = select.selectedOptions[0].dataset.stack; };
            select.addEventListener('change', show);
            show();
        });
        root.querySelectorAll('[data-range]').forEach(function (range) {
            var out = range.parentNode.querySelector('[data-range-out]');
            range.addEventListener('input', function () { out.textContent = range.value + (out.dataset.unit || ''); });
        });
        root.querySelectorAll('[data-image-field]').forEach(function (box) {
            var input = box.querySelector('[data-image-input]');
            var preview = box.querySelector('[data-image-preview]');
            box.querySelector('[data-image-choose]').addEventListener('click', function () {
                xp.openPicker(true, function (item) {
                    input.value = item.id;
                    preview.innerHTML = '<img src="' + esc(item.url) + '" alt="">';
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                });
            });
            box.querySelector('[data-image-remove]').addEventListener('click', function () {
                input.value = '';
                preview.innerHTML = '';
                input.dispatchEvent(new Event('input', { bubbles: true }));
            });
        });
    };
    wireInputs(document);

    // endregion

    // region Saving without leaving the page (customize, layout)

    var saveForm = function (form, before, after) {
        if (before) before();
        var button = form.querySelector('button[type=submit]');
        if (button) button.classList.add('is-loading');
        status(form, 'Saving…');
        var url = form.action + (form.action.indexOf('?') < 0 ? '?' : '&') + 'format=json';
        return fetch(url, { method: 'POST', body: new FormData(form), credentials: 'same-origin' })
            .then(function (response) { return response.json().then(function (data) { return { ok: response.ok, data: data }; }); })
            .then(function (result) {
                if (!result.ok || !result.data.ok) throw new Error(result.data.error || 'It didn\'t save.');
                dirty = false;
                status(form, 'Saved ✓', 'ok');
                if (after) after(result.data);
                reloadPreview();
            })
            .catch(function (error) { status(form, error.message || 'It didn\'t save: check your connection.', 'error'); })
            .finally(function () { if (button) button.classList.remove('is-loading'); });
    };

    var liveForm = document.querySelector('[data-live-form]');
    if (liveForm) {
        liveForm.addEventListener('input', function () { dirty = true; status(liveForm, 'Unsaved changes'); });
        liveForm.addEventListener('change', function () { dirty = true; status(liveForm, 'Unsaved changes'); });
        liveForm.addEventListener('submit', function (event) { event.preventDefault(); saveForm(liveForm); });
        document.addEventListener('keydown', function (event) {
            if (event.defaultPrevented) return;   // a code box already saved
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') { event.preventDefault(); saveForm(liveForm); }
        });
    }

    // endregion

    // region Layout builder

    var layoutForm = document.getElementById('layout-form');
    if (layoutForm) {
        var data = JSON.parse(layoutForm.dataset.layout);
        var state = data.layout;
        var root = layoutForm.querySelector('[data-layout-root]');
        var input = layoutForm.querySelector('[data-layout-input]');
        var open = {};
        var images = data.images || {};
        var dragId = null;

        var newId = function () { return Math.random().toString(16).slice(2, 10).padEnd(8, '0'); };
        var changed = function () { dirty = true; status(layoutForm, 'Unsaved changes'); };

        var find = function (id) {
            for (var region in state) {
                var i = state[region].findIndex(function (b) { return b.id === id; });
                if (i >= 0) return { region: region, index: i, block: state[region][i] };
            }
            return null;
        };

        var summary = function (block) {
            var text = block.title || block.caption || block.label || '';
            if (!text && block.type === 'links') text = (block.links || '').split('\n').map(function (l) { return l.split('|')[0].trim(); }).filter(Boolean).join(' · ');
            if (!text && block.type === 'text') text = (block.body || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
            if (!text && block.type === 'image') text = block.image ? 'An image' : 'No image chosen yet';
            return text.length > 60 ? text.slice(0, 60) + '…' : text;
        };

        var fieldHtml = function (field, block) {
            var value = block[field.key];
            var name = 'f-' + block.id + '-' + field.key;
            var help = field.help ? '<p class="help">' + esc(field.help) + '</p>' : '';
            var control;
            switch (field.type) {
                case 'toggle':
                    return '<div class="field"><label class="checkbox setting-toggle"><input type="checkbox" data-key="' + field.key + '"' + (value ? ' checked' : '') + '> <span>' + esc(field.label) + '</span></label>' + help + '</div>';
                case 'textarea': case 'html': case 'links':
                    control = '<textarea class="textarea is-size-7' + (field.type === 'textarea' ? '' : ' is-family-code') + '" rows="' + (field.type === 'html' ? 5 : 3) + '" data-key="' + field.key + '" placeholder="' + esc(field.type === 'links' ? 'Home | /' : (field.placeholder || '')) + '">' + esc(value || '') + '</textarea>';
                    break;
                case 'select': case 'font':
                    control = '<div class="select is-small is-fullwidth"><select data-key="' + field.key + '">' + field.options.map(function (o) {
                        return '<option value="' + esc(o.value) + '"' + (o.value === value ? ' selected' : '') + '>' + esc(o.label) + '</option>';
                    }).join('') + '</select></div>';
                    break;
                case 'number':
                    control = '<input class="input is-small" type="number" data-key="' + field.key + '" value="' + esc(value) + '" min="' + field.min + '" max="' + field.max + '" step="' + field.step + '">';
                    break;
                case 'categories':
                    var ticked = Array.isArray(value) ? value : [];
                    control = '<div class="category-ticks" data-cats="' + field.key + '">' + (data.categories || []).map(function (c) {
                        return '<label class="checkbox' + (c.sub ? ' is-sub' : '') + '"><input type="checkbox" value="' + esc(c.slug) + '"' + (ticked.indexOf(c.slug) >= 0 ? ' checked' : '') + '> ' + esc(c.name) + '</label>';
                    }).join('') + ((data.categories || []).length ? '' : '<p class="help">No categories yet: add them in Articles → Categories.</p>') + '</div>';
                    break;
                case 'color':
                    control = '<input type="color" data-key="' + field.key + '" value="' + esc(value || '#000000') + '">';
                    break;
                case 'image':
                    control = '<div class="image-field"><figure class="cover-preview" data-block-image>' + (value && images[value] ? '<img src="' + esc(images[value]) + '" alt="">' : '') + '</figure>'
                        + '<div class="buttons"><button type="button" class="button is-small" data-choose="' + field.key + '">Choose image</button>'
                        + '<button type="button" class="button is-small is-danger is-light" data-clear="' + field.key + '">Remove</button></div></div>';
                    break;
                default:
                    control = '<input class="input is-small" type="text" data-key="' + field.key + '" value="' + esc(value || '') + '" placeholder="' + esc(field.placeholder || '') + '">';
            }
            return '<div class="field"><label class="label is-small" for="' + name + '">' + esc(field.label) + '</label><div class="control">' + control + '</div>' + help + '</div>';
        };

        var blockHtml = function (block, region) {
            var type = data.types[block.type];
            var regionOptions = Object.keys(data.regions).map(function (key) {
                return '<option value="' + key + '"' + (key === region ? ' selected' : '') + '>' + esc(data.regions[key].label) + '</option>';
            }).join('');
            var showOptions = Object.keys(data.show).map(function (key) {
                return '<option value="' + key + '"' + (key === block.show ? ' selected' : '') + '>' + esc(data.show[key]) + '</option>';
            }).join('');
            return '<li class="layout-block' + (open[block.id] ? ' is-open' : '') + '" draggable="true" data-id="' + block.id + '">'
                + '<div class="layout-block-head">'
                + '<span class="layout-handle" title="Drag to move">⋮⋮</span>'
                + '<button type="button" class="layout-block-title" data-toggle aria-expanded="' + (open[block.id] ? 'true' : 'false') + '">'
                + '<span class="layout-icon">' + esc(type.icon) + '</span><strong>' + esc(type.label) + '</strong>'
                + '<span class="layout-summary" data-summary>' + esc(summary(block)) + '</span></button>'
                + (block.show !== 'everywhere' ? '<span class="tag is-light is-small">' + esc(data.show[block.show]) + '</span>' : '')
                + '<span class="layout-tools"><button type="button" class="button is-small is-white" data-move="-1" title="Move up">↑</button>'
                + '<button type="button" class="button is-small is-white" data-move="1" title="Move down">↓</button>'
                + '<button type="button" class="button is-small is-white has-text-danger" data-remove title="Remove">✕</button></span>'
                + '</div>'
                + '<div class="layout-block-form"' + (open[block.id] ? '' : ' hidden') + '>'
                + type.fields.map(function (f) { return fieldHtml(f, block); }).join('')
                + '<div class="columns is-mobile is-gapless layout-where"><div class="column"><label class="label is-small">Show on</label><div class="select is-small"><select data-show>' + showOptions + '</select></div></div>'
                + '<div class="column"><label class="label is-small">Region</label><div class="select is-small"><select data-region-move>' + regionOptions + '</select></div></div></div>'
                + '</div></li>';
        };

        var render = function () {
            root.innerHTML = Object.keys(data.regions).map(function (key) {
                var region = data.regions[key];
                var blocks = state[key] || [];
                return '<section class="box layout-region" data-region="' + key + '">'
                    + '<p class="has-text-weight-bold mb-0">' + esc(region.label) + ' <span class="tag is-rounded">' + blocks.length + '</span></p>'
                    + (region.help ? '<p class="help mt-0 mb-2">' + esc(region.help) + '</p>' : '')
                    + '<ol class="layout-blocks" data-drop="' + key + '">' + blocks.map(function (b) { return blockHtml(b, key); }).join('')
                    + (blocks.length ? '' : '<li class="layout-empty">Empty: drop a block here or add one.</li>') + '</ol>'
                    + '<div class="layout-add field has-addons"><div class="control is-expanded"><div class="select is-small is-fullwidth"><select data-add-type>'
                    + Object.keys(data.types).map(function (t) { return '<option value="' + t + '">' + esc(data.types[t].icon + '  ' + data.types[t].label) + '</option>'; }).join('')
                    + '</select></div></div><div class="control"><button type="button" class="button is-small" data-add>+ Add block</button></div></div>'
                    + '</section>';
            }).join('');
        };

        // Editing a block's fields: update the state in place (no redraw, so typing keeps its focus).
        root.addEventListener('input', function (event) {
            var li = event.target.closest('.layout-block');
            if (!li) return;
            var block = find(li.dataset.id).block;
            var cats = event.target.closest('[data-cats]');
            if (cats) {
                block[cats.dataset.cats] = Array.prototype.map.call(cats.querySelectorAll('input:checked'), function (i) { return i.value; });
                changed();
                return;
            }
            var key = event.target.dataset.key;
            if (key) {
                block[key] = event.target.type === 'checkbox' ? event.target.checked : (event.target.type === 'number' ? Number(event.target.value) : event.target.value);
                li.querySelector('[data-summary]').textContent = summary(block);
                changed();
            }
        });
        root.addEventListener('change', function (event) {
            var li = event.target.closest('.layout-block');
            if (!li) return;
            var found = find(li.dataset.id);
            if (event.target.matches('[data-show]')) { found.block.show = event.target.value; changed(); render(); }
            if (event.target.matches('[data-region-move]')) {
                state[found.region].splice(found.index, 1);
                (state[event.target.value] = state[event.target.value] || []).push(found.block);
                changed(); render();
            }
            if (event.target.dataset.key && event.target.tagName === 'SELECT') {
                found.block[event.target.dataset.key] = event.target.value;
                changed();
            }
        });

        root.addEventListener('click', function (event) {
            var button = event.target.closest('button');
            if (!button) return;
            var section = button.closest('.layout-region');
            var li = button.closest('.layout-block');
            var found = li ? find(li.dataset.id) : null;

            if (button.hasAttribute('data-add')) {
                var type = section.querySelector('[data-add-type]').value;
                var block = { id: newId(), type: type, show: 'everywhere' };
                data.types[type].fields.forEach(function (f) { block[f.key] = f['default']; });
                (state[section.dataset.region] = state[section.dataset.region] || []).push(block);
                open[block.id] = true;
                changed(); render();
                var added = root.querySelector('[data-id="' + block.id + '"] input, [data-id="' + block.id + '"] textarea');
                if (added) added.focus();
            } else if (button.hasAttribute('data-toggle')) {
                open[found.block.id] = !open[found.block.id];
                li.classList.toggle('is-open', open[found.block.id]);
                li.querySelector('.layout-block-form').hidden = !open[found.block.id];
                button.setAttribute('aria-expanded', open[found.block.id] ? 'true' : 'false');
            } else if (button.hasAttribute('data-move')) {
                var list = state[found.region];
                var to = found.index + Number(button.dataset.move);
                if (to < 0 || to >= list.length) return;
                list.splice(to, 0, list.splice(found.index, 1)[0]);
                changed(); render();
            } else if (button.hasAttribute('data-remove')) {
                if (!confirm('Remove this ' + data.types[found.block.type].label.toLowerCase() + ' block?')) return;
                state[found.region].splice(found.index, 1);
                changed(); render();
            } else if (button.dataset.choose) {
                xp.openPicker(true, function (item) {
                    found.block[button.dataset.choose] = item.id;
                    images[item.id] = item.url;
                    changed(); render();
                });
            } else if (button.dataset.clear) {
                found.block[button.dataset.clear] = 0;
                changed(); render();
            }
        });

        // Drag and drop, within a region and between regions.
        var marker = document.createElement('li');
        marker.className = 'layout-marker';
        root.addEventListener('dragstart', function (event) {
            var li = event.target.closest && event.target.closest('.layout-block');
            if (!li || event.target.closest('input, textarea, select')) return;
            dragId = li.dataset.id;
            li.classList.add('is-dragging');
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', dragId);
        });
        root.addEventListener('dragend', function () {
            dragId = null;
            marker.remove();
            root.querySelectorAll('.is-dragging, .is-drop-target').forEach(function (el) { el.classList.remove('is-dragging', 'is-drop-target'); });
        });
        root.addEventListener('dragover', function (event) {
            var list = event.target.closest && event.target.closest('[data-drop]');
            if (!dragId || !list) return;
            event.preventDefault();
            root.querySelectorAll('.is-drop-target').forEach(function (el) { el.classList.remove('is-drop-target'); });
            list.classList.add('is-drop-target');
            var after = Array.prototype.find.call(list.querySelectorAll('.layout-block:not(.is-dragging)'), function (item) {
                var box = item.getBoundingClientRect();
                return event.clientY < box.top + box.height / 2;
            });
            after ? list.insertBefore(marker, after) : list.appendChild(marker);
        });
        root.addEventListener('drop', function (event) {
            var list = event.target.closest && event.target.closest('[data-drop]');
            if (!dragId || !list) return;
            event.preventDefault();
            var found = find(dragId);
            var index = Array.prototype.filter.call(list.children, function (el) { return el === marker || (el.classList.contains('layout-block') && !el.classList.contains('is-dragging')); }).indexOf(marker);
            state[found.region].splice(found.index, 1);
            var target = state[list.dataset.drop] = state[list.dataset.drop] || [];
            target.splice(index < 0 ? target.length : index, 0, found.block);
            dragId = null;
            changed(); render();
        });

        layoutForm.addEventListener('submit', function (event) {
            event.preventDefault();
            saveForm(layoutForm, function () { input.value = JSON.stringify(state); }, function (result) {
                // The server cleans the layout (and names new blocks): carry on from its version.
                state = result.layout;
                render();
            });
        });
        document.addEventListener('keydown', function (event) {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') { event.preventDefault(); layoutForm.requestSubmit(); }
        });

        render();
    }

    // endregion

    // region Menu editor (Admin → Pages → Menu)

    var menuForm = document.getElementById('menu-form');
    if (menuForm) {
        var menuData = JSON.parse(menuForm.dataset.menu);
        var pagesById = {};
        menuData.pages.forEach(function (p) { pagesById[p.id] = p; });
        var categoriesById = {};
        (menuData.categories || []).forEach(function (c) { categoriesById[c.id] = c; });
        var rows = [];   // the menu as a flat list: each item with depth 0 (top) or 1 (under the item above)
        menuData.items.forEach(function (item) {
            rows.push(Object.assign({}, item, { depth: 0 }));
            (item.children || []).forEach(function (child) { rows.push(Object.assign({}, child, { depth: 1 })); });
        });
        var list = menuForm.querySelector('[data-menu-root]');
        var menuDrag = null;
        var menuChanged = function () { dirty = true; status(menuForm, 'Unsaved changes'); };
        var uid = function () { return Math.random().toString(16).slice(2, 10).padEnd(8, '0'); };

        // A top item and the sub-items that follow it move together.
        var blockOf = function (index) {
            var end = index + 1;
            if (rows[index].depth === 0) while (end < rows.length && rows[end].depth === 1) end++;
            return [index, end];
        };
        var normalize = function () { if (rows.length) rows[0].depth = 0; };

        var describe = function (row) {
            if (row.kind === 'home') return { tag: 'Home', placeholder: 'Home', note: 'The front page' };
            if (row.kind === 'page') {
                var page = pagesById[row.page];
                if (!page) return { tag: 'Page', placeholder: 'Deleted page', note: 'This page no longer exists: remove it.' };
                return { tag: 'Page', placeholder: page.title, note: page.path + (page.published ? '' : ' · a draft: hidden until it\'s published') };
            }
            if (row.kind === 'category') {
                var category = categoriesById[row.category];
                if (!category) return { tag: 'Category', placeholder: 'Deleted category', note: 'This category no longer exists: remove it.' };
                return { tag: 'Category', placeholder: category.title.split(' › ').pop(), note: category.path };
            }
            return { tag: 'Link', placeholder: row.url, note: '' };
        };

        var renderMenu = function () {
            list.innerHTML = rows.map(function (row, i) {
                var d = describe(row);
                return '<li class="menu-row depth-' + row.depth + '" draggable="true" data-index="' + i + '">'
                    + '<span class="layout-handle" title="Drag to move">⋮⋮</span>'
                    + '<span class="tag is-light is-small">' + esc(d.tag) + '</span>'
                    + '<div class="menu-row-fields"><input class="input is-small" data-field="label" value="' + esc(row.label) + '" placeholder="' + esc(d.placeholder) + '" aria-label="Label">'
                    + (row.kind === 'link' ? '<input class="input is-small" data-field="url" value="' + esc(row.url) + '" placeholder="https://…" aria-label="Link">' : '')
                    + '<div class="select is-small"><select data-field="show" aria-label="Show to" title="Who it shows to (people only ever see links to what they may see)">'
                    + (menuData.show || []).map(function (o) { return '<option value="' + esc(o.value) + '"' + ((row.show || '') === o.value ? ' selected' : '') + '>' + esc(o.label) + '</option>'; }).join('')
                    + '</select></div>'
                    + (d.note ? '<p class="help mt-0">' + esc(d.note) + '</p>' : '') + '</div>'
                    + '<span class="layout-tools">'
                    + '<button type="button" class="button is-small is-white" data-do="up" title="Move up">↑</button>'
                    + '<button type="button" class="button is-small is-white" data-do="down" title="Move down">↓</button>'
                    + (row.depth === 0 ? '<button type="button" class="button is-small is-white" data-do="in" title="Put it under the item above (a sub-menu)"' + (i === 0 ? ' disabled' : '') + '>→</button>'
                                       : '<button type="button" class="button is-small is-white" data-do="out" title="Back to the top level">←</button>')
                    + '<button type="button" class="button is-small is-white has-text-danger" data-do="remove" title="Remove">✕</button></span></li>';
            }).join('') || '<li class="layout-empty">The menu is empty: add Home, pages, categories or links below.</li>';
        };

        list.addEventListener('input', function (event) {
            var li = event.target.closest('[data-index]');
            if (!li || !event.target.dataset.field) return;
            rows[Number(li.dataset.index)][event.target.dataset.field] = event.target.value;
            menuChanged();
        });
        list.addEventListener('click', function (event) {
            var button = event.target.closest('button[data-do]');
            if (!button) return;
            var i = Number(button.closest('[data-index]').dataset.index);
            var block = blockOf(i), moving;
            switch (button.dataset.do) {
                case 'up':
                    if (i === 0) return;
                    if (rows[i].depth === 0) {
                        var prev = i - 1; while (prev > 0 && rows[prev].depth === 1) prev--;
                        moving = rows.splice(block[0], block[1] - block[0]);
                        rows.splice.apply(rows, [prev, 0].concat(moving));
                    } else rows.splice(i - 1, 0, rows.splice(i, 1)[0]);
                    break;
                case 'down':
                    if (block[1] >= rows.length) return;
                    if (rows[i].depth === 0) {
                        var next = blockOf(block[1]);
                        moving = rows.splice(block[0], block[1] - block[0]);
                        rows.splice.apply(rows, [block[0] + (next[1] - next[0]), 0].concat(moving));
                    } else rows.splice(i + 1, 0, rows.splice(i, 1)[0]);
                    break;
                case 'in':
                    // Its own sub-items come along, at the same level.
                    for (var k = block[0]; k < block[1]; k++) rows[k].depth = 1;
                    break;
                case 'out': rows[i].depth = 0; break;
                case 'remove': rows.splice(block[0], block[1] - block[0]); break;
            }
            normalize(); menuChanged(); renderMenu();
        });

        // Drag and drop: a top item brings its sub-items; drop on the right half of an item to tuck under it.
        var menuMarker = document.createElement('li');
        menuMarker.className = 'layout-marker';
        list.addEventListener('dragstart', function (event) {
            var li = event.target.closest && event.target.closest('[data-index]');
            if (!li || event.target.closest('input')) return;
            menuDrag = Number(li.dataset.index);
            li.classList.add('is-dragging');
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', String(menuDrag));
        });
        list.addEventListener('dragend', function () { menuDrag = null; menuMarker.remove(); renderMenu(); });
        list.addEventListener('dragover', function (event) {
            if (menuDrag === null) return;
            event.preventDefault();
            var after = Array.prototype.find.call(list.querySelectorAll('[data-index]:not(.is-dragging)'), function (item) {
                var box = item.getBoundingClientRect();
                return event.clientY < box.top + box.height / 2;
            });
            after ? list.insertBefore(menuMarker, after) : list.appendChild(menuMarker);
        });
        list.addEventListener('drop', function (event) {
            if (menuDrag === null) return;
            event.preventDefault();
            var target = menuMarker.nextElementSibling && menuMarker.nextElementSibling.dataset.index !== undefined ? Number(menuMarker.nextElementSibling.dataset.index) : rows.length;
            var block = blockOf(menuDrag);
            if (target > block[0] && target < block[1]) return;   // into itself
            var moving = rows.splice(block[0], block[1] - block[0]);
            if (target > block[0]) target -= moving.length;
            rows.splice.apply(rows, [target, 0].concat(moving));
            // Dropped between two sub-items: it becomes one too.
            if (moving.length === 1 && rows[target + 1] && rows[target + 1].depth === 1 && target > 0) moving[0].depth = 1;
            normalize(); menuDrag = null; menuChanged(); renderMenu();
        });

        // Adding
        var pageSelect = menuForm.querySelector('[data-add-page]');
        pageSelect.innerHTML = menuData.pages.length
            ? menuData.pages.map(function (p) { return '<option value="' + p.id + '">' + esc(p.title + (p.published ? '' : ' (draft)')) + '</option>'; }).join('')
            : '<option value="">No pages yet</option>';
        var categorySelect = menuForm.querySelector('[data-add-category]');
        if (categorySelect) categorySelect.innerHTML = (menuData.categories || []).length
            ? menuData.categories.map(function (c) { return '<option value="' + c.id + '">' + esc(c.title) + '</option>'; }).join('')
            : '<option value="">No categories yet</option>';
        var addError = menuForm.querySelector('[data-add-error]');
        menuForm.querySelectorAll('[data-add]').forEach(function (button) {
            button.addEventListener('click', function () {
                addError.textContent = '';
                var row = { id: uid(), kind: button.dataset.add, label: '', page: 0, category: 0, url: '', depth: 0, children: [] };
                if (row.kind === 'category') {
                    if (!categorySelect || !categorySelect.value) { addError.textContent = 'Create a category first (Articles → Categories).'; return; }
                    row.category = Number(categorySelect.value);
                }
                if (row.kind === 'page') {
                    if (!pageSelect.value) { addError.textContent = 'Create a page first (Pages → New page).'; return; }
                    row.page = Number(pageSelect.value);
                }
                if (row.kind === 'link') {
                    var url = menuForm.querySelector('[data-add-url]').value.trim();
                    if (!/^(https?:\/\/[^\/]|mailto:|tel:|\/(?!\/)|#)/i.test(url)) { addError.textContent = 'Links start with https://, / (a page of this site), # or mailto:.'; return; }
                    row.url = url;
                    row.label = menuForm.querySelector('[data-add-label]').value.trim();
                    menuForm.querySelector('[data-add-url]').value = '';
                    menuForm.querySelector('[data-add-label]').value = '';
                }
                rows.push(row);
                menuChanged(); renderMenu();
            });
        });

        menuForm.addEventListener('submit', function (event) {
            event.preventDefault();
            saveForm(menuForm, function () {
                var tree = [];
                rows.forEach(function (row) {
                    var item = { id: row.id, kind: row.kind, label: row.label, page: row.page, category: row.category || 0, url: row.url, show: row.show || '', children: [] };
                    if (row.depth === 1 && tree.length) tree[tree.length - 1].children.push(item); else tree.push(item);
                });
                menuForm.querySelector('[data-menu-input]').value = JSON.stringify(tree);
            });
        });
        document.addEventListener('keydown', function (event) {
            if (event.defaultPrevented) return;
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') { event.preventDefault(); menuForm.requestSubmit(); }
        });
        renderMenu();
    }

    // endregion

    // region Code highlighting (CodeMirror, with phpxe's own syntax on top of HTML)

    var CM = window.CodeMirror;
    if (CM && !CM.modes.phpxe) {
        // phpxe on top of HTML: {variables}, control tags (<if>, <foreach>...), components (<theme-x>, <region>) and
        // class: toggles get their own colours. Braces only count when they look like a variable, as in phpxe itself.
        CM.defineMode('phpxe', function (config) {
            return CM.overlayMode(CM.getMode(config, 'htmlmixed'), {
                token: function (stream) {
                    if (stream.match(/^\{\.\.\.[A-Za-z_][\w.\-]*\}/) || stream.match(/^\{[A-Za-z_][\w.\-]*(?:\[[^\]{}\s]*\])*\??\}/)) return 'phpxe-var';
                    if (stream.match(/^<\/?(?:if|elseif|else|foreach|is_first|is_last|is_at|children|slot)(?=[\s>\/])/)) return 'phpxe-flow';
                    if (stream.match(/^<\/?(?:theme-[a-z0-9-]+|region|block)(?=[\s>\/])/)) return 'phpxe-component';
                    if (stream.match(/^class:[\w-]+(?==)/)) return 'phpxe-attr';
                    stream.next();
                    while (!stream.eol() && !/[{<c]/.test(stream.peek())) stream.next();
                    return null;
                }
            });
        });
    }
    var MODES = { html: 'phpxe', css: 'css', javascript: 'javascript', json: { name: 'javascript', json: true }, svg: 'xml', text: null };

    /** A CodeMirror editor in place of a textarea (which it keeps in step), or null without CodeMirror. */
    var codeEditor = function (textarea, mode, onSave) {
        if (!CM) return null;
        var editor = CM.fromTextArea(textarea, {
            mode: MODES[mode] === undefined ? null : MODES[mode],
            lineNumbers: true,
            indentUnit: 4, tabSize: 4, indentWithTabs: false,
            readOnly: textarea.hasAttribute('readonly'),
            autoCloseTags: mode === 'html' || mode === 'svg',
            matchTags: { bothTags: true },
            matchBrackets: true,
            autoCloseBrackets: true,
            styleActiveLine: true,
            viewportMargin: 50,
            extraKeys: {
                'Tab': function (cm) { cm.somethingSelected() ? cm.indentSelection('add') : cm.replaceSelection('    ', 'end'); },
                'Shift-Tab': function (cm) { cm.indentSelection('subtract'); },
                'Ctrl-/': 'toggleComment', 'Cmd-/': 'toggleComment',
                'Ctrl-S': function () { if (onSave) onSave(); }, 'Cmd-S': function () { if (onSave) onSave(); },
                'Ctrl-F': 'findPersistent', 'Cmd-F': 'findPersistent'
            }
        });
        editor.on('change', function () { editor.save(); textarea.dispatchEvent(new Event('input', { bubbles: true })); });
        return editor;
    };

    // Smaller code boxes (Customize → Additional CSS).
    document.querySelectorAll('textarea[data-code-mode]').forEach(function (textarea) {
        var editor = codeEditor(textarea, textarea.dataset.codeMode, function () { if (liveForm) saveForm(liveForm); });
        if (editor) editor.getWrapperElement().classList.add('is-compact');
    });

    // endregion

    // region Theme editor (code)

    var codeForm = document.querySelector('[data-code-form]');
    if (codeForm) {
        var code = codeForm.querySelector('[data-code]');
        var errorBox = codeForm.querySelector('[data-code-error]');
        var readonly = code.hasAttribute('readonly');
        var editor = null;

        code.addEventListener('keydown', function (event) {
            if (readonly) return;
            if (event.key === 'Tab' && !event.ctrlKey && !event.metaKey && !event.altKey) {
                event.preventDefault();
                var start = code.selectionStart, end = code.selectionEnd;
                var before = code.value.slice(0, start), selected = code.value.slice(start, end);
                if (selected.indexOf('\n') >= 0) {
                    // Indent or outdent every selected line.
                    var lineStart = before.lastIndexOf('\n') + 1;
                    var block = code.value.slice(lineStart, end);
                    var changedBlock = event.shiftKey ? block.replace(/^( {1,4}|\t)/gm, '') : block.replace(/^/gm, '    ');
                    code.setRangeText(changedBlock, lineStart, end, 'select');
                } else if (event.shiftKey) {
                    var ls = before.lastIndexOf('\n') + 1;
                    var m = /^( {1,4}|\t)/.exec(code.value.slice(ls));
                    if (m) code.setRangeText('', ls, ls + m[0].length, 'end');
                } else {
                    code.setRangeText('    ', start, end, 'end');
                }
                dirty = true;
            } else if (event.key === 'Enter' && !event.shiftKey) {
                // Keep the indentation of the line above.
                var pos = code.selectionStart;
                var line = code.value.slice(code.value.lastIndexOf('\n', pos - 1) + 1, pos);
                var indent = /^\s*/.exec(line)[0];
                if (indent) { event.preventDefault(); code.setRangeText('\n' + indent, pos, code.selectionEnd, 'end'); dirty = true; }
            }
        });
        code.addEventListener('input', function () { dirty = true; status(codeForm, 'Unsaved changes'); });

        var save = function () {
            if (readonly) return;
            if (editor) editor.save();
            var button = codeForm.querySelector('button[type=submit]');
            if (button) button.classList.add('is-loading');
            status(codeForm, 'Saving…');
            var url = codeForm.action + (codeForm.action.indexOf('?') < 0 ? '?' : '&') + 'format=json';
            fetch(url, { method: 'POST', body: new FormData(codeForm), credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (result) {
                    if (result.saved) dirty = false;
                    status(codeForm, result.built ? 'Saved and built ✓' : (result.saved ? 'Saved, but it doesn\'t build' : 'Not saved'), result.built ? 'ok' : 'error');
                    errorBox.hidden = !result.error;
                    errorBox.textContent = result.error || '';
                    if (result.needsConfirm) askToConfirm(result.message);
                    markError(result.error);
                })
                .catch(function () { status(codeForm, 'It didn\'t save: check your connection.', 'error'); })
                .finally(function () { if (button) button.classList.remove('is-loading'); });
        };

        // Saving theme code needs a recent password confirmation: ask in place, then save again (no work is lost).
        var confirmBox = document.querySelector('[data-confirm-box]');
        var askToConfirm = function (message) {
            status(codeForm, 'Confirm your password to save', 'error');
            if (!confirmBox) return;
            confirmBox.hidden = false;
            confirmBox.querySelector('[data-confirm-error]').textContent = message && message.indexOf('isn') >= 0 ? message : '';
            confirmBox.scrollIntoView({ block: 'center' });
            confirmBox.querySelector('[data-confirm-password]').focus();
        };
        if (confirmBox) {
            confirmBox.addEventListener('submit', function (event) {
                event.preventDefault();
                var button = confirmBox.querySelector('button');
                button.classList.add('is-loading');
                var url = confirmBox.action + (confirmBox.action.indexOf('?') < 0 ? '?' : '&') + 'format=json';
                fetch(url, { method: 'POST', body: new FormData(confirmBox), credentials: 'same-origin' })
                    .then(function (response) { return response.json(); })
                    .then(function (result) {
                        if (!result.ok) { confirmBox.querySelector('[data-confirm-error]').textContent = result.error || 'That didn\'t work.'; return; }
                        confirmBox.hidden = true;
                        confirmBox.querySelector('[data-confirm-password]').value = '';
                        document.querySelectorAll('input[name=password]:not([data-confirm-password])').forEach(function (input) { input.remove(); });
                        if (dirty) save(); else status(codeForm, 'Confirmed for 15 minutes', 'ok');
                    })
                    .catch(function () { confirmBox.querySelector('[data-confirm-error]').textContent = 'Check your connection and try again.'; })
                    .finally(function () { button.classList.remove('is-loading'); });
            });
        }

        // A compile error names "file:line:column": mark that line when it's this file.
        var marked = null;
        var markError = function (error) {
            if (!editor) return;
            if (marked !== null) { editor.removeLineClass(marked, 'background', 'cm-error-line'); marked = null; }
            var path = codeForm.querySelector('[name=path]').value;
            var m = error && new RegExp(path.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\)?:(\\d+):(\\d+)').exec(error);
            if (!m) return;
            marked = Number(m[1]) - 1;
            editor.addLineClass(marked, 'background', 'cm-error-line');
            editor.scrollIntoView({ line: marked, ch: 0 }, 120);
        };

        editor = codeEditor(code, code.dataset.mode || 'text', save);
        codeForm.addEventListener('submit', function (event) { event.preventDefault(); save(); });
        document.addEventListener('keydown', function (event) {
            if (event.defaultPrevented) return;   // CodeMirror already saved
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') { event.preventDefault(); save(); }
        });
        markError(codeForm.dataset.buildError || '');
    }

    // endregion
})();
