// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// DASHBOARD JAVASCRIPT
// ============================================================


// Get the sidebar

const sidebar = document.getElementById("sidebar");


// Get mobile menu button

const menuButton = document.getElementById("menuButton");


// ============================================================
// MOBILE SIDEBAR
// ============================================================

menuButton.addEventListener("click", function () {

    sidebar.classList.toggle("show");

});


// ============================================================
// CLOSE SIDEBAR WHEN A NAVIGATION ITEM IS CLICKED
// ON MOBILE
// ============================================================

const navigationItems =
    document.querySelectorAll(".nav-item");


navigationItems.forEach(function (item) {

    item.addEventListener("click", function () {

        if (window.innerWidth <= 850) {

            sidebar.classList.remove("show");

        }

    });

});