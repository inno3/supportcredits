/**
 * SupportCredits module JavaScript
 * CSP-compliant event handlers — no inline onclick/onchange attributes.
 */

document.addEventListener('DOMContentLoaded', function () {

    // ── Confirm-action: handles data-confirm on links, buttons, and inputs ─────
    document.addEventListener('click', function (e) {
        var el = e.target.closest('a.confirm-action, button.confirm-action, input.confirm-action');
        if (!el) {
            return;
        }
        var msg = el.getAttribute('data-confirm');
        if (msg && !window.confirm(msg)) {
            e.preventDefault();
        }
    });

    // ── Print button (rapport_pdf): data-print="1" triggers window.print() ─────
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-action="print"]');
        if (btn) {
            window.print();
        }
    });

    // ── Copy public URL button (client_view.php) ───────────────────────────────
    var dataShare = document.getElementById('sc-share-data');
    if (dataShare) {
        var shareUrl = dataShare.getAttribute('data-url') || '';
        var msgCopied = dataShare.getAttribute('data-msg-copied') || 'Lien copié';
        var msgManual = dataShare.getAttribute('data-msg-manual') || 'Copiez ce lien';
        var btnShare = document.getElementById('sc-btn-share');
        if (btnShare && shareUrl) {
            btnShare.addEventListener('click', function (e) {
                e.preventDefault();
                if (navigator.clipboard) {
                    navigator.clipboard.writeText(shareUrl).then(function () {
                        var origHtml = btnShare.innerHTML;
                        var origBg   = btnShare.style.background;
                        var origColor = btnShare.style.color;
                        btnShare.innerHTML = '<span class="fas fa-check pictofixedwidth"></span> ' + msgCopied;
                        btnShare.style.background = '#27ae60';
                        btnShare.style.color = '#fff';
                        setTimeout(function () {
                            btnShare.innerHTML = origHtml;
                            btnShare.style.background = origBg;
                            btnShare.style.color = origColor;
                        }, 2000);
                    });
                } else {
                    window.prompt(msgManual, shareUrl);
                }
            });
        }
    }

    // ── unlinked_tickets.php — toggle all checkboxes ──────────────────────────
    // "Tout cocher" / "Tout décocher" links use data-toggle-all="true/false"
    document.addEventListener('click', function (e) {
        var link = e.target.closest('[data-toggle-all]');
        if (!link) {
            return;
        }
        e.preventDefault();
        var checked = link.getAttribute('data-toggle-all') === 'true';
        var target  = link.getAttribute('data-target') || '.ticket_cb';
        var syncId  = link.getAttribute('data-sync-id');
        document.querySelectorAll(target).forEach(function (cb) {
            cb.checked = checked;
        });
        if (syncId) {
            var syncEl = document.getElementById(syncId);
            if (syncEl) {
                syncEl.checked = checked;
            }
        }
        // Trigger capacity update if present
        if (typeof updateCapacity === 'function') {
            updateCapacity();
        }
        if (typeof autoSelectComplexityFromSeverity === 'function') {
            autoSelectComplexityFromSeverity();
        }
    });

    // check_all checkbox syncs .ticket_cb
    var checkAll = document.getElementById('check_all');
    if (checkAll) {
        checkAll.addEventListener('change', function () {
            document.querySelectorAll('.ticket_cb').forEach(function (cb) {
                cb.checked = checkAll.checked;
            });
            if (typeof updateCapacity === 'function') {
                updateCapacity();
            }
            if (typeof autoSelectComplexityFromSeverity === 'function') {
                autoSelectComplexityFromSeverity();
            }
        });
    }
    var checkAllLinked = document.getElementById('check_all_linked');
    if (checkAllLinked) {
        checkAllLinked.addEventListener('change', function () {
            document.querySelectorAll('.linked_cb').forEach(function (cb) {
                cb.checked = checkAllLinked.checked;
            });
        });
    }

    // ── Qualify panel (fiche ticket native) — toggle overlay ─────────────────
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-sc-qualify-toggle]')) {
            var ov = document.getElementById('sc-qualify-overlay');
            if (ov) {
                ov.style.display = 'flex';
            }
            return;
        }
        if (e.target.closest('[data-sc-qualify-close]') || e.target.matches('[data-sc-qualify-overlay]')) {
            var ov2 = document.getElementById('sc-qualify-overlay');
            if (ov2) {
                ov2.style.display = 'none';
            }
        }
    });

    // ── Qualify panel — enable custom-cost input only when "Évaluation libre" ─
    // Délégation au niveau document : robuste même si le panneau est injecté
    // après DOMContentLoaded (rendu dans la barre d'actions de ticket/card.php).
    document.addEventListener('change', function (e) {
        if (!e.target.classList || !e.target.classList.contains('sc-complexity-radio')) {
            return;
        }
        var customInput = document.getElementById('sc-custom-cost');
        if (!customInput) {
            return;
        }
        if (e.target.value === 'custom') {
            customInput.disabled = false;
            customInput.required = true;
            customInput.focus();
        } else {
            customInput.disabled = true;
            customInput.required = false;
        }
    });

    // Balance inline widget — loaded from data bridge div
    var balanceData = document.getElementById('sc-balance-ajax-data');
    if (balanceData) {
        var ajaxUrl = balanceData.getAttribute('data-ajax-url') || '';

        function scUpdateBalance(socid) {
            var el  = document.getElementById('sc-balance-inline');
            var val = document.getElementById('sc-balance-value');
            if (!el || !val) {
                return;
            }
            if (!socid) {
                el.style.display = 'none';
                return;
            }
            var tokenEl = document.querySelector('meta[name="anti-csrf-token"]');
            var token = tokenEl ? tokenEl.getAttribute('content') : '';
            // Fallback: try to read cookie
            if (!token) {
                var m = document.cookie.match(/(?:^|;)\s*DOLCOOKIEFORTOKEN=([^;]+)/);
                token = m ? decodeURIComponent(m[1]) : '';
            }
            fetch(ajaxUrl + '?socid=' + encodeURIComponent(socid) + '&token=' + encodeURIComponent(token))
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    el.style.display = 'flex';
                    if (d.total >= 0) {
                        var color = d.total > 5 ? '#27ae60' : (d.total > 0 ? '#e67e22' : '#e74c3c');
                        val.innerHTML = '<strong style="color:' + color + '">' + d.total + ' ticket(s) disponible(s)</strong>';
                    } else {
                        val.textContent = 'Aucun carnet actif';
                    }
                }).catch(function () {});
        }

        var s = document.querySelector('select[name="fk_soc"], select[name="socid"], input[name="fk_soc"]');
        if (s) {
            s.addEventListener('change', function () { scUpdateBalance(this.value); });
            if (s.value) {
                scUpdateBalance(s.value);
            }
        }
        // select2 compatibility
        if (typeof window.jQuery !== 'undefined' && typeof window.jQuery.fn.select2 !== 'undefined') {
            window.jQuery(document).on('change', 'select[name="fk_soc"], select[name="socid"]', function () {
                scUpdateBalance(window.jQuery(this).val());
            });
        }
    }

});
