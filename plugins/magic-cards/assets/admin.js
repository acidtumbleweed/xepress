// Magic: The Gathering plugin, admin page: clicking a [[Card|SET]] button copies it.
document.addEventListener('click', function (e) {
    var button = e.target.closest('.mtg-copy');
    if (!button) return;
    var text = button.dataset.copy, label = button.textContent;
    var done = function () { button.textContent = 'Copied ✓'; setTimeout(function () { button.textContent = label; }, 1200); };
    if (navigator.clipboard) navigator.clipboard.writeText(text).then(done, function () { window.prompt('Copy this:', text); });
    else window.prompt('Copy this:', text);
});
