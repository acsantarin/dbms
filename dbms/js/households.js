// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// HOUSEHOLDS PAGE JAVASCRIPT
// ============================================================


// ============================================================
// MOBILE SIDEBAR
// ============================================================

const sidebar =
    document.getElementById("sidebar");

const menuButton =
    document.getElementById("menuButton");


if (menuButton && sidebar) menuButton.addEventListener(
    "click",
    function () {

        sidebar.classList.toggle("show");

    }
);


// ============================================================
// SEARCH AND FILTER
// ============================================================

const searchInput =
    document.getElementById("householdSearch");

const purokFilter =
    document.getElementById("purokFilter");

const memberFilter =
    document.getElementById("memberFilter");

const tableBody =
    document.getElementById("householdTableBody");

const noResults =
    document.getElementById("noResults");

const resultCount =
    document.getElementById("resultCount");


function filterHouseholds() {

    const searchValue =
        searchInput.value
            .toLowerCase()
            .trim();


    const selectedPurok =
        purokFilter.value;


    const selectedSize =
        memberFilter.value;


    const rows =
        tableBody.querySelectorAll("tr");


    let visibleCount = 0;


    rows.forEach(function (row) {


        const id =
            row.dataset.id;


        const head =
            row.dataset.head;


        const address =
            row.dataset.address;


        const purok =
            row.dataset.purok;


        const members =
            parseInt(
                row.dataset.members
            );


        // Search

        const matchesSearch =

            id.includes(searchValue) ||

            head.includes(searchValue) ||

            address.includes(searchValue);


        // Purok

        const matchesPurok =

            selectedPurok === "all" ||

            purok === selectedPurok;


        // Household size

        let matchesSize = true;


        if (selectedSize === "small") {

            matchesSize =
                members >= 1 &&
                members <= 3;

        }


        else if (selectedSize === "medium") {

            matchesSize =
                members >= 4 &&
                members <= 5;

        }


        else if (selectedSize === "large") {

            matchesSize =
                members >= 6;

        }


        // Final result

        if (
            matchesSearch &&
            matchesPurok &&
            matchesSize
        ) {

            row.style.display = "";

            visibleCount++;

        }

        else {

            row.style.display = "none";

        }

    });


    // No result message

    if (visibleCount === 0) {

        noResults.style.display =
            "block";

    }

    else {

        noResults.style.display =
            "none";

    }


    // Count

    resultCount.textContent =
        "Showing " +
        visibleCount +
        " households";

}


// ============================================================
// SEARCH LISTENER
// ============================================================

if (searchInput) searchInput.addEventListener(
    "input",
    filterHouseholds
);


// ============================================================
// PUROK FILTER
// ============================================================

if (purokFilter) purokFilter.addEventListener(
    "change",
    filterHouseholds
);


// ============================================================
// MEMBER FILTER
// ============================================================

if (memberFilter) memberFilter.addEventListener(
    "change",
    filterHouseholds
);


// Add, View, and Edit are real links rendered by the PHP page.
