/**
 * SupportCredits — unlinked_tickets.js
 * CSP-compliant handlers for the unlinked tickets assignment page.
 * Replaces the inline <script> block that depended on PHP variables.
 * Data is passed via a hidden #sc-unlinked-data element with data attributes.
 */

document.addEventListener('DOMContentLoaded', function () {

    // ── Read data bridge ───────────────────────────────────────────────────────
    var dataEl = document.getElementById('sc-unlinked-data');
    var SOCS_WITH_CARNET = [];
    if (dataEl) {
        try {
            SOCS_WITH_CARNET = JSON.parse(dataEl.getAttribute('data-socs') || '[]');
        } catch (e) {
            SOCS_WITH_CARNET = [];
        }
    }

    // ── Autocomplete client ───────────────────────────────────────────────────
    var input  = document.getElementById('search_soc_input');
    var hidden = document.getElementById('search_fk_soc');
    var box    = document.getElementById('soc_suggestions');
    if (input && box) {
        input.addEventListener('input', function () {
            var q = this.value.toLowerCase().trim();
            hidden.value = '';
            box.innerHTML = '';
            if (q.length < 1) { box.style.display = 'none'; return; }

            var matches = SOCS_WITH_CARNET.filter(function (s) {
                return s.nom.toLowerCase().indexOf(q) !== -1;
            });

            if (matches.length === 0) { box.style.display = 'none'; return; }

            matches.forEach(function (s) {
                var div = document.createElement('div');
                div.textContent = s.nom;
                div.style.cssText = 'padding:8px 12px;cursor:pointer;border-bottom:1px solid #f0f0f0';
                div.addEventListener('mouseenter', function () { this.style.background = '#f0f4ff'; });
                div.addEventListener('mouseleave', function () { this.style.background = ''; });
                div.addEventListener('mousedown', function (e) {
                    e.preventDefault();
                    input.value  = s.nom;
                    hidden.value = s.id;
                    box.style.display = 'none';
                    filterCarnetBySoc(s.id);
                });
                box.appendChild(div);
            });
            box.style.display = 'block';
        });

        input.addEventListener('blur', function () {
            setTimeout(function () { box.style.display = 'none'; }, 200);
        });

        input.addEventListener('focus', function () {
            box.style.left  = input.offsetLeft + 'px';
            box.style.top   = (input.offsetTop + input.offsetHeight) + 'px';
            box.style.width = input.offsetWidth + 'px';
        });
    }

    // ── Filtre le select carnet quand on choisit un client ─────────────��──────
    function filterCarnetBySoc(socId) {
        var sel = document.getElementById('fk_carnet');
        if (!sel) { return; }
        Array.from(sel.options).forEach(function (opt) {
            if (!opt.value) { return; }
            opt.style.display = (!socId || opt.dataset.soc == socId) ? '' : 'none';
        });
        sel.value = '';
        updateCapacity();
    }

    // ── Sélection des checkboxes ──────────────────────────────────────────────
    function toggleAll(checked) {
        document.querySelectorAll('.ticket_cb').forEach(function (cb) { cb.checked = checked; });
        var ca = document.getElementById('check_all');
        if (ca) { ca.checked = checked; }
        updateCapacity();
        autoSelectComplexityFromSeverity();
    }

    function toggleAllLinked(checked) {
        document.querySelectorAll('.linked_cb').forEach(function (cb) { cb.checked = checked; });
        var ca = document.getElementById('check_all_linked');
        if (ca) { ca.checked = checked; }
    }

    // Expose globally for data-toggle-all handlers in supportcredits.js
    window.toggleAll       = toggleAll;
    window.toggleAllLinked = toggleAllLinked;

    // ── Pré-sélectionne la complexité ─────────────────────────────────────────
    function autoSelectComplexityFromSeverity() {
        var checked = document.querySelectorAll('.ticket_cb:checked');
        if (checked.length === 0) { return; }
        var prefilled = null;
        var allSame = true;
        checked.forEach(function (cb) {
            var row = cb.closest('tr');
            var p = row ? row.dataset.prefilled : '';
            if (prefilled === null) { prefilled = p; }
            else if (prefilled !== p) { allSame = false; }
        });
        if (allSame && prefilled) {
            var sel = document.getElementById('complexity');
            if (sel) {
                sel.value = prefilled;
                updateCapacity();
            }
        }
    }

    window.autoSelectComplexityFromSeverity = autoSelectComplexityFromSeverity;

    // ── Indicateur capacité en temps réel ────────────────────────────────────
    function updateCapacity() {
        var carnetSel  = document.getElementById('fk_carnet');
        var complexSel = document.getElementById('complexity');
        var info       = document.getElementById('capacity_info');
        if (!carnetSel || !complexSel || !info) { return; }

        var checked   = document.querySelectorAll('.ticket_cb:checked');
        var nb        = checked.length;
        var costOpt   = complexSel.options[complexSel.selectedIndex];
        var cost      = costOpt ? parseInt(costOpt.dataset.cost || 1) : 1;
        var carnetOpt = carnetSel.options[carnetSel.selectedIndex];
        var remaining = carnetOpt ? parseInt(carnetOpt.dataset.remaining || 0) : 0;
        var carnetSoc = carnetOpt ? carnetOpt.dataset.soc : null;
        var total     = nb * cost;
        var noDebitEl = document.getElementById('no_debit');
        var noDebit   = noDebitEl && noDebitEl.checked;

        if (!nb || !carnetSel.value) {
            info.innerHTML = '<em style="color:#999">Cochez des tickets et choisissez un carnet</em>';
            info.style.background = '#fff'; info.style.borderColor = '#ddd';
            return;
        }

        var wrongSoc = 0;
        checked.forEach(function (cb) {
            var row = cb.closest('tr');
            if (row && carnetSoc && row.dataset.soc && row.dataset.soc != carnetSoc) { wrongSoc++; }
        });
        if (wrongSoc > 0) {
            info.innerHTML = '<span class="fas fa-exclamation-triangle" style="color:#e67e22"></span> <strong style="color:#e74c3c">' + wrongSoc + ' ticket(s) appartiennent à un autre client que ce carnet.</strong>';
            info.style.background = '#fff5f5'; info.style.borderColor = '#e74c3c';
            return;
        }

        if (noDebit) {
            info.innerHTML = '<span class="fas fa-paperclip"></span> <strong>' + nb + ' ticket(s)</strong> à rattacher sans débit';
            info.style.background = '#f5f5ff'; info.style.borderColor = '#3498db';
            return;
        }

        if (total > remaining) {
            info.innerHTML = '<span class="fas fa-times-circle" style="color:#e74c3c"></span> <strong style="color:#e74c3c">Insuffisant : ' + nb + ' × ' + cost + ' = ' + total + ' crédits, seulement ' + remaining + ' disponibles.</strong>';
            info.style.background = '#fff5f5'; info.style.borderColor = '#e74c3c';
        } else {
            info.innerHTML = '<span class="fas fa-check-circle" style="color:#27ae60"></span> <strong style="color:#27ae60">' + nb + ' × ' + cost + ' = ' + total + ' crédits</strong> — ' + remaining + ' dispo → <strong>' + (remaining - total) + '</strong> après';
            info.style.background = '#f5fff5'; info.style.borderColor = '#27ae60';
        }
    }

    window.updateCapacity = updateCapacity;

    // ── Prepare submit (affecter) ─────────────────────────────────────────────
    function prepareSubmit() {
        var checked = document.querySelectorAll('.ticket_cb:checked');
        if (checked.length === 0) { alert('Cochez au moins un ticket.'); return false; }
        var carnet = document.getElementById('fk_carnet');
        if (!carnet || !carnet.value) { alert('Choisissez un carnet.'); return false; }
        var form = document.getElementById('batch_form');
        form.querySelectorAll('input[name="ticket_ids[]"]').forEach(function (el) { el.remove(); });
        checked.forEach(function (cb) {
            var inp = document.createElement('input');
            inp.type = 'hidden'; inp.name = 'ticket_ids[]'; inp.value = cb.value;
            form.appendChild(inp);
        });
        return true;
    }

    function prepareUnlinkSubmit() {
        var checked = document.querySelectorAll('.linked_cb:checked');
        if (checked.length === 0) { alert('Cochez au moins une liaison.'); return false; }
        return true;
    }

    // ── Button event listeners ────────────────────────────────────────────────
    var btnAffecter = document.getElementById('btn-affecter');
    if (btnAffecter) {
        btnAffecter.addEventListener('click', function (e) {
            if (!prepareSubmit()) {
                e.preventDefault();
            }
        });
    }

    var btnDetacher = document.getElementById('btn-detacher');
    if (btnDetacher) {
        btnDetacher.addEventListener('click', function (e) {
            if (!prepareUnlinkSubmit()) {
                e.preventDefault();
                return;
            }
            var msg = btnDetacher.getAttribute('data-confirm') || 'Détacher ?';
            if (!window.confirm(msg)) {
                e.preventDefault();
            }
        });
    }

    // ── "Tout cocher/décocher" links ──────────────────────────────────────────
    var lnkAll = document.getElementById('lnk-toggle-all');
    if (lnkAll) {
        lnkAll.addEventListener('click', function (e) {
            e.preventDefault();
            toggleAll(true);
        });
    }
    var lnkNone = document.getElementById('lnk-toggle-none');
    if (lnkNone) {
        lnkNone.addEventListener('click', function (e) {
            e.preventDefault();
            toggleAll(false);
        });
    }
    var lnkAllLinked = document.getElementById('lnk-toggle-all-linked');
    if (lnkAllLinked) {
        lnkAllLinked.addEventListener('click', function (e) {
            e.preventDefault();
            toggleAllLinked(true);
        });
    }
    var lnkNoneLinked = document.getElementById('lnk-toggle-none-linked');
    if (lnkNoneLinked) {
        lnkNoneLinked.addEventListener('click', function (e) {
            e.preventDefault();
            toggleAllLinked(false);
        });
    }

    // check_all syncs .ticket_cb
    var checkAll = document.getElementById('check_all');
    if (checkAll) {
        checkAll.addEventListener('change', function () {
            toggleAll(this.checked);
        });
    }
    var checkAllLinked = document.getElementById('check_all_linked');
    if (checkAllLinked) {
        checkAllLinked.addEventListener('change', function () {
            toggleAllLinked(this.checked);
        });
    }

    // ticket_cb change listeners
    document.querySelectorAll('.ticket_cb').forEach(function (cb) {
        cb.addEventListener('change', function () { updateCapacity(); autoSelectComplexityFromSeverity(); });
    });
    var cs = document.getElementById('fk_carnet');
    var cc = document.getElementById('complexity');
    var nd = document.getElementById('no_debit');
    if (cs) { cs.addEventListener('change', updateCapacity); }
    if (cc) { cc.addEventListener('change', updateCapacity); }
    if (nd) { nd.addEventListener('change', updateCapacity); }

});
