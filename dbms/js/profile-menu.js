// Close the shared profile dropdown when the user clicks outside it or presses Escape.
document.addEventListener('click', function (event) {
    document.querySelectorAll('.bms-profile-menu[open]').forEach(function (menu) {
        if (!menu.contains(event.target)) {
            menu.removeAttribute('open');
        }
    });
});

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        document.querySelectorAll('.bms-profile-menu[open]').forEach(function (menu) {
            menu.removeAttribute('open');
            var trigger = menu.querySelector('.bms-profile-trigger');
            if (trigger) trigger.focus();
        });
    }
});
