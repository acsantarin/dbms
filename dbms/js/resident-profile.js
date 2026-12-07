// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// RESIDENT PROFILE JAVASCRIPT
// ============================================================


// ============================================================
// MOBILE SIDEBAR
// ============================================================

const sidebar =
    document.getElementById("sidebar");

const menuButton =
    document.getElementById("menuButton");


if (sidebar && menuButton) {

    menuButton.addEventListener("click", function () {

        sidebar.classList.toggle("show");

    });

}


// ============================================================
// PRINT PROFILE
// ============================================================

const printProfileButton =
    document.getElementById("printProfileButton");


if (printProfileButton) {

    printProfileButton.addEventListener(
        "click",
        function () {

            window.print();

        }
    );

}


// Edit Profile and Upload Document are links now
// (edit_resident.php and documents.php), so they need no script here.
