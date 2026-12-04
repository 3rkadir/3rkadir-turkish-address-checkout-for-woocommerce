/* 3r-Türkiye, İl, İlçe Seçme Eklentisi – checkout script (classic + Checkout Block). */
(function ($) {
    'use strict';
    if (typeof wctasData === 'undefined') return;

    var D = wctasData;
    var L = D.labels;
    var INV = D.invoice || {};
    var PROV = D.cities || {}; // province name => database id
    var PROVF = {};
    $.each(Object.keys(PROV), function (_, n) { PROVF[n.replace(/I/g, 'ı').replace(/İ/g, 'i').toLowerCase()] = n; });
    // "Adana" (WooCommerce state name) and "ADANA" (registry) are the same province.
    function canon(name) { return PROV[name] ? name : (PROVF[String(name || '').replace(/I/g, 'ı').replace(/İ/g, 'i').toLowerCase()] || ''); }
    var PROVINCES = $.map(Object.keys(PROV), function (n) { return n; }).sort(function (a, b) { return a.localeCompare(b, 'tr'); });

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    var FOLD = { 'ç': 'c', 'ğ': 'g', 'ı': 'i', 'ö': 'o', 'ş': 's', 'ü': 'u', 'â': 'a', 'î': 'i', 'û': 'u' };
    // Turkish-aware, accent-insensitive text for searching ("istanbul" finds "İstanbul").
    function fold(text) {
        return String(text || '').replace(/I/g, 'ı').replace(/İ/g, 'i').toLowerCase()
            .replace(/[çğıöşüâîû]/g, function (c) { return FOLD[c]; }).replace(/\s+/g, ' ').trim();
    }

    function field(prefix, name) {
        var $f = $('#' + prefix + '_' + name);
        if (!$f.length) $f = $('#' + prefix + '-' + name);
        return $f;
    }

    // Write a value so that React-controlled inputs (Checkout Block) notice it.
    function setNative($el, value) {
        if (!$el || !$el.length) return;
        var el = $el[0];
        var proto = el.tagName === 'SELECT' ? window.HTMLSelectElement.prototype : window.HTMLInputElement.prototype;
        var desc = Object.getOwnPropertyDescriptor(proto, 'value');
        if (desc && desc.set) desc.set.call(el, value); else $el.val(value);
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }

    /* ------------------------------------------------------------------ */
    /* Data (static files; the browser caches them)                        */
    /* ------------------------------------------------------------------ */

    var nbCache = {}, distCache = {};

    function request(action, data) {
        return $.ajax({ url: D.ajaxUrl, method: 'GET', dataType: 'json', data: $.extend({ action: action, nonce: D.nonce }, data) })
            .then(function (res) { return res && res.success ? res.data : $.Deferred().reject().promise(); });
    }
    // Lists never change between requests: keep the answer for the page's lifetime.
    function cached(store, key, make) {
        if (!store[key]) { store[key] = make(); store[key].fail(function () { delete store[key]; }); }
        return store[key];
    }
    function getDistricts(provinceId) {
        return cached(distCache, provinceId, function () {
            return request('wctas_get_districts', { city_id: provinceId }).then(function (rows) {
                return $.map(rows, function (r) { return { id: r.id, name: r.name }; });
            });
        });
    }
    function getNeighborhoods(districtId) {
        return cached(nbCache, districtId, function () {
            return request('wctas_get_neighborhoods', { district_id: districtId }).then(function (rows) {
                return $.map(rows, function (r) { return { id: r.id, name: r.name, postcode: r.postcode || '' }; });
            });
        });
    }

    // Tax offices per province plate id: { "34": ["Kadıköy", ...] } (optional file; free text still works without it).
    var taxPromise = null;
    function getTaxOffices(provinceName) {
        if (!INV.taxData || !provinceName) return $.Deferred().resolve([]).promise();
        if (!taxPromise) taxPromise = $.getJSON(D.dataUrl + 'vergi-daireleri.json').fail(function () { taxPromise = null; });
        return taxPromise.then(function (all) { return all[fold(provinceName)] || []; }, function () { return []; });
    }
    // Best office for an address: same name as the district, or the only one of the province.
    function pickOffice(rows, district, province) {
        var f = fold(district), hit = '';
        // 1) office named like the district ("Kadıköy", "Kadıköy Merkez"); 2) "Merkez" district: office named like the province.
        var names = [f, f + ' merkez'];
        if (f === 'merkez' || f === fold(province)) names.push(fold(province));
        $.each(names, function (_, want) {
            $.each(rows, function (_, n) { if (fold(n) === want) { hit = n; return false; } });
            if (hit) return false;
        });
        return hit || (rows.length === 1 ? rows[0] : '');
    }
    /**
     * Fills a tax-office <select> with the offices of the province and, unless the customer already chose one,
     * selects the one that matches the district. Calls done(value) when the selection changed automatically.
     */
    function syncTaxSelect($sel, province, district, done) {
        var my = ($sel.data('wctasTax') || 0) + 1;
        $sel.data('wctasTax', my);
        getTaxOffices(province).done(function (rows) {
            if ($sel.data('wctasTax') !== my) return;
            var current = String($sel.val() || '');
            var manual = $sel.data('wctasManual');
            var keep = current && $.inArray(current, rows) !== -1 && manual;
            fill($sel, $.map(rows, function (n) { return { id: 0, name: n }; }), L.taxPlaceholder);
            $sel.prop('disabled', !rows.length);
            var value = keep ? current : pickOffice(rows, district, province);
            $sel.val(value).trigger('wctas:refresh');
            if (value !== current && done) done(value);
        });
    }
    function watchManual($sel) {
        $sel.on('change.wctasManual', function (e) { if (e.originalEvent) $(this).data('wctasManual', true); });
    }

    /* ------------------------------------------------------------------ */
    /* Select helpers + searchable combobox                                */
    /* ------------------------------------------------------------------ */

    function fill($select, rows, placeholder) {
        if (!$select || !$select.length) return;
        $select.empty().append($('<option>', { value: '', text: placeholder }));
        $.each(rows || [], function (_, row) {
            var $o = $('<option>', { value: row.name, text: row.name }).attr('data-id', String(row.id));
            if (row.postcode) $o.attr('data-postcode', row.postcode);
            $select.append($o);
        });
        $select.prop('disabled', !rows || !rows.length).trigger('wctas:refresh');
    }
    function selectedId($select) {
        return parseInt($select.find('option:selected').attr('data-id'), 10) || 0;
    }

    // Replaces the look of a <select> with a searchable list (bottom sheet on phones).
    // The native select stays in the DOM as the single source of truth, so forms, validation and tests keep working.
    function enhance($select) {
        if (!$select.length || $select.data('wctasCombo')) return;
        $select.data('wctasCombo', true);
        var $root = $('<div class="wctas-combo"></div>');
        var $btn = $('<button type="button" class="wctas-combo-btn" aria-haspopup="listbox" aria-expanded="false"></button>');
        var $panel = $('<div class="wctas-combo-panel" hidden></div>');
        var $head = $('<div class="wctas-combo-head"></div>');
        var $search = $('<input type="search" class="wctas-combo-search" autocomplete="off" spellcheck="false">').attr({ placeholder: L.search, 'aria-label': L.search });
        var $close = $('<button type="button" class="wctas-combo-close"></button>').attr('aria-label', L.close).text('×');
        var $list = $('<ul class="wctas-combo-list" role="listbox"></ul>');
        $head.append($search, $close);
        $panel.append($head, $list);
        $root.append($btn, $panel);
        $select.addClass('wctas-native').attr({ 'aria-hidden': 'true', tabindex: '-1' }).after($root);
        var active = -1;

        function refresh() {
            var $sel = $select.find('option:selected');
            var empty = !$select.val();
            $btn.text(empty ? ($select.find('option').first().text() || '') : $sel.text())
                .toggleClass('is-placeholder', empty).prop('disabled', $select.prop('disabled'));
        }
        function render() {
            var q = fold($search.val());
            $list.empty();
            var shown = 0;
            $select.find('option').each(function () {
                var v = this.value;
                if (v === '' || (q && fold(this.text).indexOf(q) === -1) || shown >= 400) return;
                shown++;
                $('<li role="option"></li>').text(this.text).attr('data-value', v)
                    .toggleClass('is-selected', v === $select.val()).appendTo($list);
            });
            if (!shown) $('<li class="wctas-combo-empty"></li>').text(L.noResult).appendTo($list);
            active = -1;
            setActive($list.find('.is-selected').length ? $list.children().index($list.find('.is-selected')) : 0);
        }
        function setActive(i) {
            var $items = $list.children('[role=option]');
            if (!$items.length) return;
            active = Math.max(0, Math.min(i, $items.length - 1));
            $items.removeClass('is-active').eq(active).addClass('is-active');
            var el = $items.get(active);
            if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
        }
        function open() {
            if ($btn.prop('disabled')) return;
            $('.wctas-combo.is-open').not($root).trigger('wctas:close');
            $root.addClass('is-open');
            $panel.prop('hidden', false);
            $btn.attr('aria-expanded', 'true');
            $search.val('');
            render();
            $search.trigger('focus');
        }
        function close(focus) {
            $root.removeClass('is-open');
            $panel.prop('hidden', true);
            $btn.attr('aria-expanded', 'false');
            if (focus) $btn.trigger('focus');
        }
        function pick(value) {
            close(true);
            if ($select.val() !== value) $select.val(value).trigger('change');
            refresh();
        }

        $btn.on('click', function () { $root.hasClass('is-open') ? close(true) : open(); });
        $close.on('click', function () { close(true); });
        $search.on('input', render).on('keydown', function (e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); setActive(active + 1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(active - 1); }
            else if (e.key === 'Enter') { e.preventDefault(); var v = $list.children('[role=option]').eq(active).attr('data-value'); if (v !== undefined) pick(v); }
            else if (e.key === 'Escape') { e.preventDefault(); close(true); }
            else if (e.key === 'Tab') { close(false); }
        });
        $list.on('click', '[role=option]', function () { pick($(this).attr('data-value')); });
        $root.on('wctas:close', function () { close(false); });
        $select.on('wctas:refresh change', refresh);
        $select.closest('.form-row').find('label[for="' + $select.attr('id') + '"]').on('click', function (e) { e.preventDefault(); open(); });
        refresh();
    }
    // One document-level listener closes every open list when clicking elsewhere.
    $(document).on('mousedown touchstart', function (e) {
        $('.wctas-combo.is-open').each(function () { if (!$.contains(this, e.target)) $(this).trigger('wctas:close'); });
    });

    /* ------------------------------------------------------------------ */
    /* Cascade: province > district > neighborhood > street                */
    /* Shared by the classic checkout and the Checkout Block.              */
    /* ------------------------------------------------------------------ */

    function applyPostcode($postcode, $neighborhood) {
        if (!D.autoPostcode || !$postcode || !$postcode.length) return;
        var code = String($neighborhood.find('option:selected').attr('data-postcode') || '');
        var current = String($postcode.val() || '');
        var last = $postcode.data('wctasAuto') || '';
        if (!$postcode.data('wctasWatch')) {
            $postcode.data('wctasWatch', true).on('input.wctasUser', function (e) {
                if (e.originalEvent && e.originalEvent.isTrusted) $(this).data('wctasTouched', true);
            });
        }
        if (code) {
            if (current === '' || current === last || !$postcode.data('wctasTouched')) {
                $postcode.data('wctasAuto', code);
                setNative($postcode, code);
            }
        } else if (current !== '' && current === last) {
            $postcode.data('wctasAuto', '');
            setNative($postcode, '');
        }
    }

    /**
     * c = { $province, $district, $neighborhood, $street?, $postcode?, commit(), onProvince?(name), onDistrict?(name) }
     * Every user action bumps `seq`; a slow answer for an earlier action is ignored.
     */
    function wire(c) {
        var seq = 0;
        var useStreet = D.streets && c.$street && c.$street.length;

        function resetBelow(level) {
            if (level < 2) fill(c.$district, [], L.district);
            if (level < 3) fill(c.$neighborhood, [], L.neighborhood);
            if (useStreet && level < 4) fill(c.$street, [], L.street);
        }
        function loadInto($select, promise, placeholder, my, done) {
            fill($select, [], L.loading);
            promise.done(function (rows) {
                if (my !== seq) return;
                fill($select, rows, placeholder);
                if (done) done(rows);
            }).fail(function () {
                if (my !== seq) return;
                fill($select, [], L.empty);
            });
        }
        function loadStreets(my, done) {
            if (!useStreet) { if (done) done(); return; }
            var districtId = selectedId(c.$district), neighborhoodId = selectedId(c.$neighborhood);
            if (!districtId || !neighborhoodId) { if (done) done(); return; }
            loadInto(c.$street, getStreets(districtId, neighborhoodId), L.street, my, done);
        }

        c.$province.off('change.wctas').on('change.wctas', function () {
            var my = ++seq, name = c.$province.val() || '', id = PROV[name] || 0;
            resetBelow(1);
            if (c.onProvince) c.onProvince(name);
            c.commit();
            if (id) loadInto(c.$district, getDistricts(id), L.district, my);
        });
        c.$district.off('change.wctas').on('change.wctas', function () {
            var my = ++seq, id = selectedId(c.$district);
            resetBelow(2);
            if (c.onDistrict) c.onDistrict(c.$district.val() || '');
            c.commit();
            if (id) loadInto(c.$neighborhood, getNeighborhoods(id), L.neighborhood, my);
        });
        c.$neighborhood.off('change.wctas').on('change.wctas', function () {
            var my = ++seq;
            resetBelow(3);
            applyPostcode(c.$postcode, c.$neighborhood);
            c.commit();
            loadStreets(my);
        });
        if (useStreet) c.$street.off('change.wctas').on('change.wctas', function () { c.commit(); });

        // Pre-select a saved or remembered address: { province, district, neighborhood, street }.
        return function restore(saved) {
            var pname = saved && canon(saved.province), pid = pname && PROV[pname];
            if (!pid) return;
            saved = $.extend({}, saved, { province: pname });
            var my = ++seq;
            c.$province.val(saved.province).trigger('wctas:refresh');
            loadInto(c.$district, getDistricts(pid), L.district, my, function () {
                c.$district.val(saved.district || '').trigger('wctas:refresh');
                var did = selectedId(c.$district);
                if (!did) return c.commit();
                loadInto(c.$neighborhood, getNeighborhoods(did), L.neighborhood, my, function () {
                    c.$neighborhood.val(saved.neighborhood || '').trigger('wctas:refresh');
                    if (!selectedId(c.$neighborhood)) return c.commit();
                    loadStreets(my, function () {
                        if (useStreet) c.$street.val(saved.street || '').trigger('wctas:refresh');
                        c.commit();
                    });
                });
            });
        };
    }

    /* ------------------------------------------------------------------ */
    /* Invoice details: TCKN / VKN                                         */
    /* ------------------------------------------------------------------ */

    function tckn(v) {
        if (!/^[1-9]\d{10}$/.test(v)) return false;
        var d = v.split('').map(Number);
        var odd = d[0] + d[2] + d[4] + d[6] + d[8], even = d[1] + d[3] + d[5] + d[7];
        if ((((odd * 7 - even) % 10) + 10) % 10 !== d[9]) return false;
        var s = 0;
        for (var i = 0; i < 10; i++) s += d[i];
        return s % 10 === d[10];
    }
    function vkn(v) {
        if (!/^\d{10}$/.test(v)) return false;
        var d = v.split('').map(Number), sum = 0;
        for (var i = 0; i < 9; i++) {
            var t = (d[i] + (9 - i)) % 10;
            var p = (t * Math.pow(2, 9 - i)) % 9;
            if (t !== 0 && p === 0) p = 9;
            sum += p;
        }
        return (10 - (sum % 10)) % 10 === d[9];
    }
    window.wctasValidators = { tckn: tckn, vkn: vkn };

    function showError($input, message) {
        var $block = $input.closest('.wc-block-components-text-input');
        if ($block.length) { // Checkout Block: same error markup as the core fields.
            $block.toggleClass('has-error', !!message).find('.wc-block-components-validation-error').remove();
            if (message) $('<div class="wc-block-components-validation-error" role="alert"><p></p></div>').appendTo($block).find('p').text(message);
            return;
        }
        var $wrap = $input.closest('.form-row');
        $wrap.toggleClass('woocommerce-invalid wctas-invalid', !!message);
        $wrap.find('.wctas-err').remove();
        if (message) $('<div class="wctas-err" role="alert"></div>').text(message).appendTo($wrap);
    }
    // Digits only, live check once the number is complete or the field is left.
    function watchNumber($input, length, check, message, requiredFlag) {
        if (!$input.length || $input.data('wctasNum')) return;
        $input.data('wctasNum', true).on('input.wctasNum', function () {
            var v = this.value.replace(/\D+/g, '').slice(0, length);
            if (v !== this.value) this.value = v;
            showError($input, v.length === length && !check(v) ? message : '');
        }).on('blur.wctasNum', function () {
            var v = this.value;
            if (v === '') showError($input, requiredFlag && requiredFlag() ? L && INV.labels.requiredErr : '');
            else showError($input, check(v) ? '' : message);
        });
    }
    // Two buttons that drive a hidden value (Bireysel / Kurumsal).
    function segmented(current, onChange) {
        var $seg = $('<div class="wctas-seg" role="radiogroup"></div>').attr('aria-label', INV.labels.title);
        $.each(['individual', 'corporate'], function (_, key) {
            $('<button type="button" role="radio"></button>').attr({ 'data-value': key, 'aria-checked': String(key === current) })
                .toggleClass('is-on', key === current).text(INV.labels[key]).appendTo($seg);
        });
        $seg.on('click', 'button', function () {
            var v = $(this).attr('data-value');
            $seg.children().each(function () {
                var on = $(this).attr('data-value') === v;
                $(this).toggleClass('is-on', on).attr('aria-checked', String(on));
            });
            onChange(v);
        });
        return $seg;
    }

    function initClassicInvoice() {
        var $type = $('#billing_wctas_invoice_type');
        if (!INV.enabled || !$type.length || $type.data('wctasInv')) return;
        $type.data('wctasInv', true);
        var $rowsInd = $('.wctas-inv-individual'), $rowsCorp = $('.wctas-inv-corporate');
        function apply(v) {
            $rowsInd.toggle(v !== 'corporate');
            $rowsCorp.toggle(v === 'corporate');
        }
        var $seg = segmented($type.val() === 'corporate' ? 'corporate' : 'individual', function (v) { $type.val(v).trigger('change'); });
        $type.addClass('wctas-native').attr({ 'aria-hidden': 'true', tabindex: '-1' }).after($seg);
        $type.on('change', function () { apply($type.val()); });
        apply($type.val());
        watchNumber($('#billing_wctas_tckn'), 11, tckn, INV.labels.tcknErr, function () { return INV.tcknRequired; });
        watchNumber($('#billing_wctas_vkn'), 10, vkn, INV.labels.vknErr, function () { return true; });
        var $tax = $('#billing_wctas_tax_office');
        if (INV.taxData && $tax.length) {
            // The server renders a text field; with the official list it becomes a searchable select of the same name.
            var $sel = $('<select></select>').attr({ id: $tax.attr('id'), name: $tax.attr('name') }).addClass('wctas-tax');
            var start = String($tax.val() || '');
            $tax.replaceWith($sel);
            $sel.append($('<option>', { value: start, text: start || L.taxPlaceholder }));
            if (start) $sel.data('wctasManual', true);
            watchManual($sel);
            enhance($sel);
            var run = function () { syncTaxSelect($sel, $('#billing_tr_province').val() || '', $('#billing_city').val() || ''); };
            $('#billing_tr_province, #billing_city').on('change.wctasTax', run);
            run();
        }
    }

    /* ------------------------------------------------------------------ */
    /* Classic checkout                                                    */
    /* ------------------------------------------------------------------ */

    function initClassic(prefix) {
        var $province = field(prefix, 'tr_province');
        var $district = field(prefix, 'city');
        var $neighborhood = field(prefix, 'neighborhood');
        if (!$province.length || !$district.length || !$neighborhood.length) return;
        // updated_checkout fires on every totals refresh: initialise each field set once.
        if ($province.data('wctasReady')) return;
        $province.data('wctasReady', true);

        var $street = field(prefix, 'wctas_street');
        $.each([$province, $district, $neighborhood, $street], function (_, $s) { enhance($s); });
        $district.prop('disabled', true).trigger('wctas:refresh');
        $neighborhood.prop('disabled', true).trigger('wctas:refresh');
        $street.prop('disabled', true).trigger('wctas:refresh');

        var restore = wire({
            $province: $province, $district: $district, $neighborhood: $neighborhood, $street: $street,
            $postcode: field(prefix, 'postcode'), commit: function () {}
        });
        // Returning customers: the server only renders the province list.
        var saved = (D.customer || {})[prefix];
        var province = $province.val() || (saved && canon(saved.province)) || '';
        if (province) restore({
            province: province,
            district: $district.val() || (saved && canon(saved.province) === province ? saved.district : ''),
            neighborhood: $neighborhood.val() || (saved && canon(saved.province) === province ? saved.neighborhood : ''),
            street: saved && canon(saved.province) === province ? saved.street : ''
        });
    }

    /* ------------------------------------------------------------------ */
    /* Checkout Block                                                      */
    /* The selectors are added under the Country field and the district is mirrored into WooCommerce's city */
    /* input. Everything travels with the order request (checkout store extension data, namespace "wctas"). */
    /* ------------------------------------------------------------------ */

    var memory = { billing: null, shipping: null };
    var invoiceMemory = null;
    var taxFor;
    var TURKEY = ['TR', 'TÜRKİYE', 'TURKİYE', 'TURKEY'];

    function norm(v) { return String(v || '').replace(/\s+/g, '').toLocaleUpperCase('tr'); }

    function publish() {
        var payload = {};
        $.each(['billing', 'shipping'], function (_, t) { if (memory[t]) payload[t] = memory[t]; });
        if (invoiceMemory) {
            payload.invoice = invoiceMemory;
            // Invoice address = billing form when it is shown, otherwise the shipping address ("use same address").
            var a = ($('.wctas-block-controls[data-type="billing"]').length && memory.billing) || memory.shipping || memory.billing || {};
            var key = (a.province || '') + '|' + (a.district || '');
            var $tax = $('#wctas-inv-tax_office');
            if (key !== taxFor && $tax.is('select')) {
                taxFor = key;
                syncTaxSelect($tax, a.province || '', a.district || '', function (v) { invoiceMemory.tax_office = v; publish(); });
            }
        }
        try {
            var actions = window.wp && window.wp.data && window.wp.data.dispatch('wc/store/checkout');
            var setter = actions && (actions.setExtensionData || actions.__unstableSetExtensionData);
            if (typeof setter === 'function') setter.call(actions, 'wctas', payload, true);
        } catch (e) { /* server-side validation reports a missing selection */ }
    }

    function nativeWrap($input, name) {
        var $w = $input.closest('.wc-block-components-address-form__' + name);
        if (!$w.length) $w = $input.closest('.wc-block-components-text-input, .wc-block-components-state-input, .wc-block-components-combobox');
        return $w.length ? $w : $input;
    }
    function toggleNative($input, name, hide) {
        if (!$input.length) return;
        nativeWrap($input, name).toggleClass('wctas-block-offscreen', hide);
        if (hide) $input.attr({ 'aria-hidden': 'true', tabindex: '-1' }); else $input.removeAttr('aria-hidden tabindex');
    }
    // A <select> built from WooCommerce's own country field markup, so theme, spacing, label and arrow are identical.
    function wcSelect($form, id, label) {
        var $tpl = $form.find('.wc-blocks-components-select').first();
        var $outer = $tpl.closest('.wc-block-components-country-input, .wc-block-components-address-form__country');
        var $wrap, $sel;
        if ($tpl.length) {
            $wrap = ($outer.length && $outer[0] !== $tpl[0] ? $outer : $tpl).clone(false, false);
            $wrap.removeClass('wc-block-components-address-form__country has-error').addClass('wctas-wcfield');
            $wrap.find('.wc-block-components-validation-error').remove();
            $wrap.find('[id]').removeAttr('id');
            $sel = $wrap.find('select').first().empty().removeAttr('name aria-invalid aria-describedby aria-hidden tabindex').attr('id', id);
            $wrap.find('.wc-blocks-components-select__container').removeClass('has-error');
            $wrap.find('label').first().attr('for', id).text(label);
        } else {
            $sel = $('<select class="wc-blocks-components-select__select" size="1"></select>').attr('id', id);
            $wrap = $('<div class="wc-blocks-components-select wctas-wcfield"><div class="wc-blocks-components-select__container"></div></div>');
            $wrap.find('.wc-blocks-components-select__container').append($('<label class="wc-blocks-components-select__label"></label>').attr('for', id).text(label), $sel);
        }
        return { $wrap: $wrap, $select: $sel };
    }
    // Text input with WooCommerce's floating-label markup; "is-active" follows focus and content like the core component.
    function wcInput(id, label, attrs, value) {
        var $i = $('<input type="text" class="wc-block-components-text-input__input">').attr($.extend({ id: id, autocomplete: 'off' }, attrs || {})).val(value || '');
        var $w = $('<div class="wc-block-components-text-input wctas-wcfield"></div>').append($i, $('<label></label>').attr('for', id).text(label));
        function sync() { $w.toggleClass('is-active', $i.is(':focus') || $i.val() !== ''); }
        $i.on('focus blur input', sync);
        sync();
        return { $wrap: $w, $input: $i, sync: sync };
    }

    function initBlocksForm(type) {
        var $state = field(type, 'state'), $city = field(type, 'city'), $country = field(type, 'country');
        var $anchor = field(type, 'address_1');
        if (!$anchor.length) $anchor = $city.length ? $city : ($state.length ? $state : $country);
        if (!$anchor.length) return;
        var $form = $anchor.closest('.wc-block-components-address-form');
        if (!$form.length) return;

        var $existing = $form.find('.wctas-block-controls[data-type="' + type + '"]');
        if ($existing.length) { refreshBlocksForm($existing, $country, $state, $city); return; }
        if ($country.length && !$country.val()) setNative($country, 'TR');

        function make(key, label, placeholder, disabled) {
            var f = wcSelect($form, 'wctas-' + type + '-' + key, label);
            f.$select.addClass('wctas-block-' + key).prop('disabled', !!disabled).append($('<option>', { value: '', text: placeholder }));
            f.$select.on('change wctas:refresh', function () { f.$wrap.find('.wc-blocks-components-select__container').toggleClass('is-active', !!f.$select.val()); });
            return f;
        }
        var fProvince = make('province', L.provinceLbl, L.city, false);
        var fDistrict = make('district', L.districtLbl, L.district, true);
        var fNeighborhood = make('neighborhood', L.neighborhoodLbl, L.neighborhood, true);
        var fStreet = D.streets ? make('street', L.streetLbl, L.street, true) : null;
        var $province = fProvince.$select, $district = fDistrict.$select, $neighborhood = fNeighborhood.$select;
        var $street = fStreet ? fStreet.$select : $();
        $.each(PROVINCES, function (_, n) { $province.append($('<option>', { value: n, text: n }).attr('data-id', String(PROV[n]))); });

        fNeighborhood.$wrap.addClass('wctas-full');
        if (fStreet) fStreet.$wrap.addClass('wctas-full');
        var $wrap = $('<div class="wctas-block-controls"></div>').toggleClass('wctas-h', !!D.horizontal).attr('data-type', type)
            .append(fProvince.$wrap, fDistrict.$wrap, fNeighborhood.$wrap);
        if (fStreet) $wrap.append(fStreet.$wrap);
        // Right above the open-address field, so the order reads: il > ilçe > mahalle > sokak > açık adres (bina, kapı no).
        var $addrWrap = $form.find('.wc-block-components-address-form__address_1').first();
        var $countryWrap = $country.length ? $country.closest('.wc-block-components-address-form__country, .wc-block-components-country-input') : $();
        if ($addrWrap.length) $wrap.insertBefore($addrWrap);
        else if ($countryWrap.length && $.contains($form[0], $countryWrap[0])) $wrap.insertAfter($countryWrap.first());
        else $form.prepend($wrap);

        function commit() {
            var c = {
                province: $province.val() || '', district: $district.val() || '',
                neighborhood: $neighborhood.val() || '', street: D.streets ? ($street.val() || '') : ''
            };
            memory[type] = c;
            if (String($city.val() || '') !== c.district) setNative($city, c.district);
            publish();
        }
        var restore = wire({
            $province: $province, $district: $district, $neighborhood: $neighborhood, $street: $street,
            $postcode: field(type, 'postcode'), commit: commit
        });

        // Remembered selection (re-mounted form) > saved address of a returning customer.
        var saved = memory[type] || (D.customer && D.customer[type]) || null;
        if (saved && saved.province) restore(saved);
        refreshBlocksForm($wrap, $country, $state, $city);
    }

    // Cheap, idempotent pass after every DOM change: country toggle, hidden native fields, inline district error.
    function refreshBlocksForm($wrap, $country, $state, $city) {
        var cv = norm($country.val());
        var turkey = !cv || TURKEY.indexOf(cv) !== -1;
        $wrap.toggle(turkey);
        toggleNative($state, 'state', turkey);
        toggleNative($city, 'city', turkey);
        var $district = $wrap.find('.wctas-block-district');
        var invalid = turkey && $city.length && nativeWrap($city, 'city').hasClass('has-error') && !$district.val();
        var $f = $district.closest('.wctas-wcfield').toggleClass('has-error', !!invalid);
        $f.find('.wc-blocks-components-select__container').toggleClass('has-error', !!invalid);
        var $msg = $f.find('.wc-block-components-validation-error');
        if (invalid && !$msg.length) $('<div class="wc-block-components-validation-error" role="alert"><p></p></div>').appendTo($f).find('p').text(L.districtErr);
        else if (!invalid) $msg.remove();
    }

    function initBlocksInvoice() {
        if (!INV.enabled) return;
        var $forms = $('.wc-block-components-address-form');
        if (!$forms.length) return;
        var $form = $forms.last();
        var $holder = $form.closest('.wc-block-components-checkout-step__content');
        if (!$holder.length) $holder = $form.parent();
        var $section = $holder.children('.wctas-invoice');
        if ($section.length) {
            var type = $form.find('.wctas-block-controls').attr('data-type') || 'billing';
            var cv = norm(field(type, 'country').val());
            $section.toggle(!cv || TURKEY.indexOf(cv) !== -1);
            publish(); // the address source may have changed (same-address toggle)
            return;
        }
        invoiceMemory = invoiceMemory || { type: 'individual', tckn: '', company: '', tax_office: '', vkn: '' };
        var inv = invoiceMemory;
        var fields = {};
        function input(key, label, opts) {
            var f = wcInput('wctas-inv-' + key, label, opts, inv[key]);
            fields[key] = f;
            f.$input.on('input', function () {
                var v = this.value.replace(key === 'tckn' || key === 'vkn' ? /\D+/g : /[\r\n]/g, '');
                inv[key] = v;
                publish();
            });
            return f.$wrap;
        }
        var $taxField;
        if (INV.taxData) {
            var ft = wcSelect($form, 'wctas-inv-tax_office', INV.labels.taxOffice);
            ft.$select.append($('<option>', { value: '', text: L.taxPlaceholder }));
            watchManual(ft.$select);
            ft.$select.on('change', function () { inv.tax_office = this.value; publish(); });
            fields.tax_office = { $select: ft.$select };
            $taxField = ft.$wrap;
        } else {
            $taxField = input('tax_office', INV.labels.taxOffice, { maxlength: 60 });
        }
        var $ind = $('<div class="wctas-inv-individual"></div>').append(input('tckn', INV.labels.tckn, { inputmode: 'numeric', maxlength: 11 }));
        var $corp = $('<div class="wctas-inv-corporate"></div>').append(
            input('company', INV.labels.company, { maxlength: 120, autocomplete: 'organization' }),
            $taxField, input('vkn', INV.labels.vkn, { inputmode: 'numeric', maxlength: 10 })
        );
        function apply() { $ind.toggle(inv.type !== 'corporate'); $corp.toggle(inv.type === 'corporate'); }
        $section = $('<div class="wctas-invoice"></div>').append(
            $('<div class="wctas-invoice-title"></div>').text(INV.labels.title),
            segmented(inv.type, function (v) { inv.type = v; apply(); publish(); }), $ind, $corp
        );
        $holder.append($section);
        taxFor = undefined;
        watchNumber($section.find('#wctas-inv-tckn'), 11, tckn, INV.labels.tcknErr, function () { return INV.tcknRequired; });
        watchNumber($section.find('#wctas-inv-vkn'), 10, vkn, INV.labels.vknErr, function () { return true; });
        apply();
        publish();
    }

    /* ------------------------------------------------------------------ */
    /* Start                                                               */
    /* ------------------------------------------------------------------ */

    // Decide by the real markup: the classic checkout always renders its fields on the server.
    function isClassic() {
        return $('form.woocommerce-checkout, form.checkout').length > 0 || $('#billing_tr_province, #shipping_tr_province').length > 0;
    }
    function initBlocks() {
        if (!$('.wc-block-components-address-form').length) return;
        initBlocksForm('billing');
        initBlocksForm('shipping');
        initBlocksInvoice();
    }
    function init() {
        if (isClassic()) { initClassic('billing'); initClassic('shipping'); initClassicInvoice(); } else { initBlocks(); }
    }

    $(document.body).on('updated_checkout', function () { if (isClassic()) init(); });
    $(function () {
        init();
        if (!isClassic() && window.MutationObserver) {
            var timer = null;
            new MutationObserver(function () {
                window.clearTimeout(timer);
                timer = window.setTimeout(function () { if (!isClassic()) initBlocks(); }, 80);
            }).observe(document.body, { childList: true, subtree: true });
        }
    });
})(jQuery);
