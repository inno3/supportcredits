/**
 * SupportCredits public portal JavaScript
 * Handles the collapsible detail toggle (sc-open class).
 */

document.addEventListener('DOMContentLoaded', function () {
    document.addEventListener('click', function (e) {
        var toggle = e.target.closest('[data-toggle-target]');
        if (!toggle) {
            return;
        }
        var targetId = toggle.getAttribute('data-toggle-target');
        var target = document.getElementById(targetId);
        if (target) {
            target.classList.toggle('sc-open');
        }
    });
});
