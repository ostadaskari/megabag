<?php
$categoryJson = json_encode($categories, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
?>
<div class="container-fluid px-0 store-search-page">
    <div class="store-search-title"><h2>Filter Search</h2><p>Browse categories and refine matching products.</p></div>
    <div class="row g-3">
        <aside class="col-12 col-lg-3">
            <section class="store-search-panel" aria-label="Product filters">
                <h3>Categories</h3>
                <div class="store-category-picker">
                    <button id="category-tree-trigger" class="store-category-trigger" type="button" aria-expanded="false" aria-controls="category-tree">
                        <span id="selected-category">Select a category to begin</span><span class="store-category-trigger-icon" aria-hidden="true">⌄</span>
                    </button>
                    <nav id="category-tree" class="store-category-tree" aria-label="Categories" hidden></nav>
                    <div id="category-tree-message" class="store-category-message" aria-live="polite" hidden></div>
                </div>
                <div class="store-search-controls">
                    <label for="product-query">Search products</label>
                    <input id="product-query" class="form-control" type="search" maxlength="120" placeholder="Part number or manufacturer">
                    <label for="sort-products">Sort by</label>
                    <select id="sort-products" class="form-select">
                        <option value="part_number">Part number</option><option value="newest">Newest</option><option value="quantity">Quantity</option>
                    </select>
                </div>
                <div id="dynamic-filters" class="store-feature-filters"></div>
                <div class="store-filter-actions"><button id="search-btn" class="btn btn-primary" type="button">Apply filters</button><button id="clear-filters" class="btn btn-outline-secondary" type="button">Clear</button></div>
            </section>
        </aside>
        <main class="col-12 col-lg-9">
            <section class="store-results-panel" aria-label="Search results">
                <div class="store-results-heading"><h2>Search Results</h2><div class="store-view-toggle"><button id="listViewBtn" class="btn btn-secondary" type="button" aria-pressed="true">List</button><button id="tableViewBtn" class="btn btn-outline-secondary" type="button" aria-pressed="false">Table</button></div></div>
                <div id="search-status" class="store-search-status" aria-live="polite">Choose a category to see products.</div>
                <div id="product-list" class="row g-3"></div><div id="product-table-container" class="table-responsive" hidden></div>
                <nav id="results-pagination" class="store-pagination" aria-label="Results pages"></nav>
            </section>
        </main>
    </div>
</div>
<script>
(() => {
    'use strict';
    const categories = <?= $categoryJson ?: '[]' ?>;
    const categoryLoadFailed = <?= !empty($categoryLoadError) ? 'true' : 'false' ?>;
    const tree = document.getElementById('category-tree');
    const treeTrigger = document.getElementById('category-tree-trigger');
    const treeMessage = document.getElementById('category-tree-message');
    const filters = document.getElementById('dynamic-filters');
    const list = document.getElementById('product-list');
    const table = document.getElementById('product-table-container');
    const status = document.getElementById('search-status');
    const pagination = document.getElementById('results-pagination');
    const queryInput = document.getElementById('product-query');
    const sortInput = document.getElementById('sort-products');
    let selectedCategory = 0;
    let currentPage = 1;
    let featureDefinitions = [];
    let responseController = null;
    let requestNumber = 0;
    let products = [];
    let viewMode = 'list';

    const safeText = value => String(value ?? '');
    const node = (tag, className, text) => { const el = document.createElement(tag); if (className) el.className = className; if (text !== undefined) el.textContent = safeText(text); return el; };

    function renderTree() {
        tree.replaceChildren();
        treeMessage.hidden = true;
        if (!categories.length) {
            tree.append(node('p', 'store-category-empty', 'No categories are available.'));
            return;
        }
        const byParent = new Map();
        const ids = new Set(categories.map(c => Number(c.id)));
        categories.forEach(category => {
            const parent = Number(category.parent_id || 0);
            if (!byParent.has(parent)) byParent.set(parent, []);
            byParent.get(parent).push(category);
        });
        const parentPath = new Set();
        let current = categories.find(c => Number(c.id) === selectedCategory);
        while (current && current.parent_id && !parentPath.has(Number(current.id))) {
            parentPath.add(Number(current.id));
            current = categories.find(c => Number(c.id) === Number(current.parent_id));
        }
        const visited = new Set();
        const build = (items, depth, ancestors) => {
            const ul = node('ul', 'store-category-list');
            for (const category of items || []) {
                const id = Number(category.id);
                if (!id || visited.has(id) || ancestors.has(id)) continue;
                visited.add(id);
                const li = node('li', 'store-category-item');
                li.style.setProperty('--category-depth', String(depth));
                const row = node('div', 'store-category-row' + (id === selectedCategory ? ' is-selected' : ''));
                const descendants = byParent.get(id) || [];
                if (descendants.length) {
                    const toggle = node('button', 'store-category-toggle', parentPath.has(id) ? '−' : '+');
                    toggle.type = 'button'; toggle.setAttribute('aria-expanded', String(parentPath.has(id)));
                    toggle.setAttribute('aria-label', (parentPath.has(id) ? 'Collapse ' : 'Expand ') + safeText(category.name));
                    row.append(toggle);
                } else row.append(node('span', 'store-category-spacer'));
                const choose = node('button', 'store-category-choice', category.name);
                choose.type = 'button'; choose.dataset.categoryId = String(id);
                choose.setAttribute('aria-current', id === selectedCategory ? 'true' : 'false');
                row.append(choose); li.append(row);
                if (descendants.length) {
                    const childPath = new Set(ancestors); childPath.add(id);
                    const childTree = build(descendants, depth + 1, childPath);
                    childTree.hidden = !parentPath.has(id);
                    li.append(childTree);
                }
                ul.append(li);
            }
            return ul;
        };
        const roots = categories.filter(c => !c.parent_id || !ids.has(Number(c.parent_id)));
        const rootTree = build(roots, 0, new Set()); tree.append(rootTree);
        for (const category of categories) if (!visited.has(Number(category.id))) tree.append(build([category], 0, new Set()));
    }

    function captureFilters() {
        return Object.fromEntries([...filters.querySelectorAll('[name]')].map(input => [input.name, input.value]));
    }

    function renderFeatures(definitions, oldValues = {}) {
        filters.replaceChildren(); featureDefinitions = definitions;
        for (const feature of definitions) {
            const options = Array.isArray(feature.options) ? feature.options : [];
            if (!options.length && ['varchar(50)', 'TEXT', 'multiselect'].includes(feature.data_type)) continue;
            const box = node('div', 'store-feature-box');
            const label = node('label', 'form-label', feature.name); label.htmlFor = `feature-${feature.id}`; box.append(label);
            let input;
            const name = `feature_${feature.id}`;
            if (['decimal(15,7)', 'range'].includes(feature.data_type)) {
                const mode = node('select', 'form-select'); mode.name = `${name}_mode`;
                mode.setAttribute('aria-label', `${feature.name} search mode`);
                mode.append(new Option('Exact value', 'exact'), new Option('Numeric range', 'range'));
                mode.value = oldValues[mode.name] === 'range' ? 'range' : 'exact'; box.append(mode);
                const units = feature.units?.length ? feature.units : [''];
                for (const side of ['exact', 'min', 'max']) {
                    const row = node('div', 'store-numeric-row'); row.dataset.numericSide = side;
                    const value = node('input', 'form-control'); value.type = 'number'; value.step = 'any';
                    value.name = name + (side === 'exact' ? '' : `_${side}`);
                    value.placeholder = {exact: 'Value', min: 'Minimum', max: 'Maximum'}[side];
                    value.setAttribute('aria-label', `${feature.name} ${value.placeholder}`);
                    if (side === 'exact') value.id = `feature-${feature.id}`;
                    value.value = oldValues[value.name] || '';
                    const unit = node('select', 'form-select'); unit.name = value.name + '_unit';
                    unit.setAttribute('aria-label', `${feature.name} ${side} unit`);
                    units.forEach(u => unit.append(new Option(u || 'No unit', u)));
                    unit.value = units.includes(oldValues[unit.name]) ? oldValues[unit.name] : units[0];
                    if (oldValues[unit.name] !== undefined && !units.includes(oldValues[unit.name])) value.value = '';
                    row.append(value, unit); box.append(row);
                }
                const updateMode = () => box.querySelectorAll('[data-numeric-side]').forEach(row => {
                    const visible = mode.value === 'exact' ? row.dataset.numericSide === 'exact' : row.dataset.numericSide !== 'exact';
                    row.hidden = !visible; row.querySelectorAll('input, select').forEach(el => el.disabled = !visible);
                });
                mode.addEventListener('change', updateMode); updateMode();
                const minUnit = box.querySelector(`[name="${name}_min_unit"]`);
                const maxUnit = box.querySelector(`[name="${name}_max_unit"]`);
                const alignRangeUnits = () => {
                    const dimension = feature.unit_dimensions?.[minUnit.value];
                    for (const option of maxUnit.options) option.disabled = Boolean(dimension && feature.unit_dimensions?.[option.value] !== dimension);
                    if (maxUnit.selectedOptions[0]?.disabled) maxUnit.value = minUnit.value;
                };
                minUnit.addEventListener('change', alignRangeUnits); alignRangeUnits();
                const clear = node('button', 'store-feature-clear', 'Clear'); clear.type = 'button';
                clear.addEventListener('click', () => { box.querySelectorAll('input').forEach(el => el.value = ''); currentPage = 1; loadResults(); });
                box.append(clear); filters.append(box); continue;
            }
            if (['varchar(50)', 'TEXT', 'multiselect'].includes(feature.data_type)) {
                input = node('select', 'form-select'); input.append(new Option('Any', ''));
                options.forEach(value => input.append(new Option(value, value)));
            } else if (feature.data_type === 'boolean') {
                input = node('select', 'form-select'); input.append(new Option('Any', ''), new Option('Yes', 'true'), new Option('No', 'false'));
            } else {
                input = node('input', 'form-control'); input.type = feature.data_type === 'decimal(15,7)' ? 'number' : 'text';
                input.placeholder = feature.data_type === 'range' ? 'For example 10-20' : 'Enter a value';
                if (input.type === 'number') input.step = 'any';
            }
            input.name = name; input.id = `feature-${feature.id}`; input.value = oldValues[name] || '';
            box.append(input);
            if (feature.data_type === 'decimal(15,7)' && feature.unit) {
                const unit = node('select', 'form-select mt-2'); unit.name = `${name}_unit`; unit.append(new Option('Any unit', ''));
                String(feature.unit).split(',').map(s => s.trim()).filter(Boolean).forEach(value => unit.append(new Option(value, value)));
                unit.value = oldValues[unit.name] || ''; box.append(unit);
            }
            const clear = node('button', 'store-feature-clear', 'Clear'); clear.type = 'button'; clear.addEventListener('click', () => { input.value = ''; currentPage = 1; loadResults(); });
            box.append(clear); filters.append(box);
        }
    }

    function requestParams(page = 1) {
        const params = new URLSearchParams(); params.set('category_id', String(selectedCategory));
        params.set('page', String(page)); params.set('q', queryInput.value.trim()); params.set('sort', sortInput.value);
        filters.querySelectorAll('[name]:not(:disabled)').forEach(input => { if (input.value.trim()) params.set(input.name, input.value.trim()); });
        return params;
    }

    function escapeHtml(value) {
        return safeText(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
    }

    function renderProducts() {
        list.replaceChildren(); table.replaceChildren();
        const validFeatures = product => {
            const seen = new Set();
            return (product.features || []).filter(f => {
                const value = safeText(f.value).trim();
                const key = `${f.name}\u0000${value}\u0000${f.unit || ''}`;
                if (!value || seen.has(key)) return false;
                seen.add(key); return true;
            });
        };
        const specifications = features => {
            const dl = node('dl', 'store-specifications');
            features.forEach(f => dl.append(node('dt', '', f.name), node('dd', '', `${safeText(f.value)} ${safeText(f.unit)}`)));
            return dl;
        };
        if (viewMode === 'list') {
            products.forEach((product, index) => {
                const col = node('div', 'col-12 col-xl-6'); const card = node('article', 'store-product-card');
                const title = node('h3', '', `${index + 1 + (currentPage - 1) * 12}. ${product.part_number}`); card.append(title);
                const details = node('div', 'store-product-details');
                [['Manufacturer', product.mfg], ['Quantity', product.qty], ['Status', product.status]].forEach(([label, value]) => { const p = node('p'); p.append(node('strong', '', `${label}: `), document.createTextNode(safeText(value) || 'N/A')); details.append(p); });
                const features = validFeatures(product);
                details.append(specifications(features.slice(0, 5)));
                if (features.length > 5) {
                    const more = node('details', 'store-more-specifications'); more.append(node('summary', '', `All specifications (${features.length})`), specifications(features)); details.append(more);
                }
                card.append(details); col.append(card); list.append(col);
            });
            table.hidden = true; list.hidden = false;
        } else {
            const t = node('table', 'table table-striped table-hover align-middle'); const thead = node('thead'); const tr = node('tr');
            ['Part number', 'Manufacturer', 'Quantity', 'Status', 'Technical specifications'].forEach(label => tr.append(node('th', '', label))); thead.append(tr); t.append(thead);
            const tbody = node('tbody');
            products.forEach(product => {
                const row = node('tr');
                [product.part_number, product.mfg, product.qty, product.status].forEach(value => row.append(node('td', '', value)));
                const cell = node('td'); const features = validFeatures(product);
                if (features.length) {
                    const button = node('button', 'store-spec-button', `View (${features.length})`); button.type = 'button'; button.setAttribute('aria-expanded', 'false');
                    const detailsRow = node('tr', 'store-spec-row'); detailsRow.id = `product-specs-${product.id}`; detailsRow.hidden = true;
                    const detailsCell = node('td'); detailsCell.colSpan = 5; detailsCell.append(specifications(features)); detailsRow.append(detailsCell);
                    button.setAttribute('aria-controls', detailsRow.id);
                    button.addEventListener('click', () => { detailsRow.hidden = !detailsRow.hidden; button.setAttribute('aria-expanded', String(!detailsRow.hidden)); button.textContent = detailsRow.hidden ? `View (${features.length})` : 'Hide'; });
                    cell.append(button); row.append(cell); tbody.append(row, detailsRow);
                } else { cell.textContent = 'No specifications'; row.append(cell); tbody.append(row); }
            });
            t.append(tbody); table.append(t); table.hidden = false; list.hidden = true;
        }
    }

    function renderPagination(meta) {
        pagination.replaceChildren();
        if (!meta || meta.total_pages <= 1) return;
        const addButton = (label, page, disabled, active = false) => {
            const button = node('button', 'store-page-button' + (active ? ' is-active' : ''), label); button.type = 'button'; button.disabled = disabled;
            button.setAttribute('aria-current', active ? 'page' : 'false'); button.addEventListener('click', () => { currentPage = page; loadResults(); }); pagination.append(button);
        };
        addButton('Previous', meta.page - 1, meta.page <= 1);
        const start = Math.max(1, Math.min(meta.page - 2, meta.total_pages - 4));
        for (let page = start; page <= Math.min(meta.total_pages, start + 4); page++) addButton(String(page), page, false, page === meta.page);
        addButton('Next', meta.page + 1, meta.page >= meta.total_pages);
    }

    async function loadResults() {
        if (!selectedCategory) return;
        if (responseController) responseController.abort();
        responseController = new AbortController(); const requestId = ++requestNumber;
        status.textContent = 'Loading products…'; pagination.replaceChildren();
        const params = requestParams(currentPage);
        try {
            const response = await fetch(`../ajax/filter_search_ajax.php?${params}`, {signal: responseController.signal, headers: {'Accept': 'application/json'}});
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Search request failed.');
            if (requestId !== requestNumber) return;
            products = Array.isArray(data.products) ? data.products : [];
            if (data.pagination) currentPage = Number(data.pagination.page) || 1;
            renderProducts();
            status.textContent = `${data.pagination?.total ?? products.length} products found`;
            renderPagination(data.pagination);
            const url = new URL(window.location.href); url.searchParams.set('category_id', String(selectedCategory)); url.searchParams.set('result_page', String(currentPage));
            [...url.searchParams.keys()].filter(key => key.startsWith('feature_')).forEach(key => url.searchParams.delete(key));
            if (queryInput.value.trim()) url.searchParams.set('q', queryInput.value.trim()); else url.searchParams.delete('q');
            if (sortInput.value !== 'part_number') url.searchParams.set('sort', sortInput.value); else url.searchParams.delete('sort');
            filters.querySelectorAll('[name]:not(:disabled)').forEach(input => { if (input.value.trim()) url.searchParams.set(input.name, input.value.trim()); else url.searchParams.delete(input.name); });
            history.replaceState(null, '', url);
        } catch (error) {
            if (error.name === 'AbortError' || requestId !== requestNumber) return;
            products = []; renderProducts(); status.textContent = error.message || 'Could not load products. Please try again.';
        }
    }

    async function chooseCategory(id, restored = {}, preservePage = false) {
        const previous = {...restored, ...captureFilters()}; selectedCategory = id; if (!preservePage) currentPage = 1; renderTree();
        document.getElementById('selected-category').textContent = categories.find(c => Number(c.id) === id)?.name || '';
        tree.hidden = true; treeTrigger.setAttribute('aria-expanded', 'false'); treeTrigger.classList.remove('is-open');
        if (responseController) responseController.abort(); const requestId = ++requestNumber;
        status.textContent = 'Loading filters…';
        const params = new URLSearchParams({category_id: String(id), page: '1'});
        try {
            const response = await fetch(`../ajax/filter_search_ajax.php?${params}`, {headers: {'Accept':'application/json'}}); const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Could not load category filters.');
            if (requestId !== requestNumber) return;
            renderFeatures(Array.isArray(data.features) ? data.features : [], previous); await loadResults();
        } catch (error) { if (requestId === requestNumber) status.textContent = error.message || 'Could not load category filters.'; }
    }

    tree.addEventListener('click', event => {
        const toggle = event.target.closest('.store-category-toggle');
        if (toggle) { const children = toggle.closest('.store-category-item')?.querySelector(':scope > .store-category-list'); if (children) { children.hidden = !children.hidden; toggle.textContent = children.hidden ? '+' : '−'; toggle.setAttribute('aria-expanded', String(!children.hidden)); } return; }
        const choice = event.target.closest('.store-category-choice'); if (choice) chooseCategory(Number(choice.dataset.categoryId));
    });
    treeTrigger.addEventListener('click', () => {
        if (categoryLoadFailed) {
            treeMessage.replaceChildren(document.createTextNode('Could not load categories. '));
            const retry = node('button', 'store-category-retry', 'Retry'); retry.type = 'button'; retry.addEventListener('click', () => window.location.reload());
            treeMessage.append(retry); treeMessage.hidden = false; return;
        }
        if (!categories.length) { treeMessage.textContent = 'No categories are available.'; treeMessage.hidden = false; return; }
        tree.hidden = !tree.hidden;
        treeTrigger.setAttribute('aria-expanded', String(!tree.hidden));
        treeTrigger.classList.toggle('is-open', !tree.hidden);
    });
    document.getElementById('search-btn').addEventListener('click', () => { currentPage = 1; loadResults(); });
    document.getElementById('clear-filters').addEventListener('click', () => { renderFeatures(featureDefinitions); queryInput.value = ''; sortInput.value = 'part_number'; currentPage = 1; loadResults(); });
    filters.addEventListener('change', () => { currentPage = 1; loadResults(); });
    queryInput.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); currentPage = 1; loadResults(); } });
    sortInput.addEventListener('change', () => { currentPage = 1; loadResults(); });
    document.getElementById('listViewBtn').addEventListener('click', event => { viewMode = 'list'; event.currentTarget.className = 'btn btn-secondary'; document.getElementById('tableViewBtn').className = 'btn btn-outline-secondary'; renderProducts(); });
    document.getElementById('tableViewBtn').addEventListener('click', event => { viewMode = 'table'; event.currentTarget.className = 'btn btn-secondary'; document.getElementById('listViewBtn').className = 'btn btn-outline-secondary'; renderProducts(); });

    renderTree();
    const initial = new URLSearchParams(window.location.search); const initialCategory = Number(initial.get('category_id'));
    if (initialCategory && categories.some(c => Number(c.id) === initialCategory)) {
        selectedCategory = initialCategory; queryInput.value = initial.get('q') || ''; sortInput.value = ['newest','quantity'].includes(initial.get('sort')) ? initial.get('sort') : 'part_number'; currentPage = Math.max(1, Number(initial.get('result_page')) || 1);
        const restored = Object.fromEntries([...initial.entries()].filter(([key]) => /^feature_\d+(?:_(?:mode|min|max|unit|min_unit|max_unit))?$/.test(key)));
        chooseCategory(initialCategory, restored, true);
    }
})();
</script>
