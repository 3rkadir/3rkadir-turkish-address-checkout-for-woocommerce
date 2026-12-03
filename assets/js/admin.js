(function () {
    'use strict';

    // ---- Tabs (remembered in the URL hash; the sticky save bar only shows on settings tabs).
    var root = document.getElementById('wctas-admin');
    if (root) {
        var tabs = root.querySelectorAll('.wctas-tabs [data-tab]');
        var panels = root.querySelectorAll('.wctas-panel');
        var show = function (name) {
            var found = false;
            tabs.forEach(function (t) { if (t.getAttribute('data-tab') === name) found = true; });
            if (!found) name = 'genel';
            tabs.forEach(function (t) {
                var on = t.getAttribute('data-tab') === name;
                t.classList.toggle('is-active', on);
                t.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            panels.forEach(function (p) {
                var on = p.getAttribute('data-panel') === name;
                p.classList.toggle('is-active', on);
                p.hidden = !on;
            });
            root.classList.toggle('is-data', name === 'veri');
            root.classList.toggle('is-premium', name === 'premium');
        };
        tabs.forEach(function (t) {
            t.addEventListener('click', function () {
                var name = t.getAttribute('data-tab');
                show(name);
                if (window.history && window.history.replaceState) window.history.replaceState(null, '', '#' + name);
            });
        });
        show((window.location.hash || '').replace('#', ''));

        // ---- Live preview of the checkout field order.
        var preview = document.getElementById('wctas-preview');
        var on = function (key) {
            var el = document.querySelector('input[name="settings[' + key + ']"]');
            return !!(el && el.checked);
        };
        var paint = function () {
            if (!preview) return;
            preview.classList.toggle('is-horizontal', on('horizontal'));
            var set = function (cls, visible) { var el = preview.querySelector(cls); if (el) el.classList.toggle('is-off', !visible); };
            set('.wctas-pv-addr2', on('show_address_2'));
            set('.wctas-pv-pc', on('show_postcode'));
            set('.wctas-pv-inv', on('invoice'));
        };
        document.querySelectorAll('input[form="wctas-settings-form"]').forEach(function (el) { el.addEventListener('change', paint); });
        paint();
    }

    // ---- Add item form: show the parent selector that matches the record type.
    var type = document.getElementById('wctas_item_type');
    var city = document.querySelector('.wctas-parent-city');
    var district = document.querySelector('.wctas-parent-district');
    var pcRow = document.querySelector('.wctas-postcode-row');
    if (type && city && district) {
        var update = function () {
            city.style.display = type.value === 'district' ? '' : 'none';
            district.style.display = type.value === 'neighborhood' ? '' : 'none';
            if (pcRow) pcRow.style.display = type.value === 'neighborhood' ? '' : 'none';
        };
        type.addEventListener('change', update);
        update();
    }

    // ---- Postcode form: province > district > neighborhood cascade.
    var pcCity = document.getElementById('wctas_pc_city');
    var pcDistrict = document.getElementById('wctas_pc_district');
    var pcNeighborhood = document.getElementById('wctas_pc_neighborhood');
    var pcMissing = document.getElementById('wctas_pc_missing');
    var pcCode = document.getElementById('wctas_pc_code');
    if (!pcCity || !pcDistrict || !pcNeighborhood || typeof wctasAdmin === 'undefined') return;

    var L = wctasAdmin.labels;
    var neighborhoods = [];

    function setOptions(select, placeholder, items, build) {
        select.innerHTML = '';
        var first = document.createElement('option');
        first.value = '';
        first.textContent = placeholder;
        select.appendChild(first);
        items.forEach(function (item) {
            var option = document.createElement('option');
            build(option, item);
            select.appendChild(option);
        });
        select.disabled = items.length === 0;
    }

    function load(action, params) {
        var query = new URLSearchParams(Object.assign({ action: action, nonce: wctasAdmin.nonce }, params));
        return fetch(wctasAdmin.ajaxUrl + '?' + query.toString(), { credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) { if (!json || !json.success) throw new Error('load'); return json.data; });
    }

    function renderNeighborhoods() {
        var onlyMissing = pcMissing && pcMissing.checked;
        var rows = neighborhoods.filter(function (row) { return !onlyMissing || !row.postcode; });
        setOptions(pcNeighborhood, rows.length || neighborhoods.length === 0 ? L.neighborhood : L.empty, rows, function (option, row) {
            option.value = row.id;
            option.dataset.postcode = row.postcode || '';
            option.textContent = row.name + ' (' + (row.postcode ? row.postcode : L.noPostcode) + ')';
        });
        pcCode.value = '';
    }

    pcCity.addEventListener('change', function () {
        neighborhoods = [];
        setOptions(pcNeighborhood, L.neighborhood, [], function () {});
        pcCode.value = '';
        if (!pcCity.value) { setOptions(pcDistrict, L.district, [], function () {}); return; }
        load('wctas_admin_districts', { city_id: pcCity.value }).then(function (rows) {
            setOptions(pcDistrict, L.district, rows, function (option, row) { option.value = row.id; option.textContent = row.name; });
        }).catch(function () { setOptions(pcDistrict, L.error, [], function () {}); });
    });

    pcDistrict.addEventListener('change', function () {
        neighborhoods = [];
        setOptions(pcNeighborhood, L.neighborhood, [], function () {});
        pcCode.value = '';
        if (!pcDistrict.value) return;
        load('wctas_admin_neighborhoods', { district_id: pcDistrict.value }).then(function (rows) {
            neighborhoods = rows;
            renderNeighborhoods();
        }).catch(function () { setOptions(pcNeighborhood, L.error, [], function () {}); });
    });

    if (pcMissing) pcMissing.addEventListener('change', renderNeighborhoods);
    pcNeighborhood.addEventListener('change', function () {
        var selected = pcNeighborhood.options[pcNeighborhood.selectedIndex];
        pcCode.value = selected && selected.dataset.postcode ? selected.dataset.postcode : '';
    });
})();
