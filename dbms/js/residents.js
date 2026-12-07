// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// RESIDENTS PAGE JAVASCRIPT
// ============================================================


// ============================================================
// MOBILE SIDEBAR
// ============================================================

const sidebar =
    document.getElementById("sidebar");

const menuButton =
    document.getElementById("menuButton");


menuButton.addEventListener("click", function () {

    sidebar.classList.toggle("show");

});


// ============================================================
// SEARCH AND FILTER ELEMENTS
// ============================================================

const searchInput =
    document.getElementById("residentSearch");

const civilStatusFilter =
    document.getElementById("civilStatusFilter");

const ageFilter =
    document.getElementById("ageFilter");

const purokFilter =
    document.getElementById("purokFilter");

const tableBody =
    document.getElementById("residentTableBody");

const noResults =
    document.getElementById("noResults");

const resultCount =
    document.getElementById("resultCount");


// ============================================================
// FILTER RESIDENTS
// ============================================================

function filterResidents() {

    const searchValue =
        searchInput.value
            .toLowerCase()
            .trim();

    const selectedCivilStatus =
        civilStatusFilter.value;

    const selectedAge =
        ageFilter.value;

    const selectedPurok =
        purokFilter.value;


    const rows =
        tableBody.querySelectorAll("tr");


    let visibleCount = 0;


    rows.forEach(function (row) {

        const name =
            row.dataset.name;

        const id =
            row.dataset.id;

        const contact =
            row.dataset.contact;

        const civilStatus =
            row.dataset.civil;

        const age =
            parseInt(row.dataset.age);

        const purok =
            row.dataset.purok;


        // Search condition

        const matchesSearch =
            name.includes(searchValue) ||
            id.includes(searchValue) ||
            contact.includes(searchValue);


        // Civil status condition

        const matchesCivil =
            selectedCivilStatus === "all" ||
            civilStatus === selectedCivilStatus;


        // Purok condition

        const matchesPurok =
            selectedPurok === "all" ||
            purok === selectedPurok;


        // Age condition

        let matchesAge = true;


        if (selectedAge === "senior") {

            matchesAge =
                age >= 60;

        }

        else if (selectedAge === "adult") {

            matchesAge =
                age >= 18 &&
                age < 60;

        }

        else if (selectedAge === "minor") {

            matchesAge =
                age < 18;

        }


        // Final result

        if (
            matchesSearch &&
            matchesCivil &&
            matchesAge &&
            matchesPurok
        ) {

            row.style.display = "";

            visibleCount++;

        } else {

            row.style.display = "none";

        }

    });


    // Show no-results message

    if (visibleCount === 0) {

        noResults.style.display = "block";

    } else {

        noResults.style.display = "none";

    }


    // Update result counter

    resultCount.textContent =
        "Showing " +
        visibleCount +
        " residents";

}


// ============================================================
// LISTEN FOR SEARCH
// ============================================================

searchInput.addEventListener(
    "input",
    filterResidents
);


// ============================================================
// LISTEN FOR FILTER CHANGES
// ============================================================

civilStatusFilter.addEventListener(
    "change",
    filterResidents
);

ageFilter.addEventListener(
    "change",
    filterResidents
);

purokFilter.addEventListener(
    "change",
    filterResidents
);


// ============================================================
// ADD RESIDENT
// ============================================================


// ============================================================
// VIEW BUTTONS
// ============================================================




// ============================================================
// EDIT BUTTONS
// ============================================================

const editButtons =
    document.querySelectorAll(".edit-button");


editButtons.forEach(function (button) {

    button.addEventListener(
        "click",
        function () {

            const row =
                button.closest("tr");

            const residentName =
                row.querySelector(
                    ".resident-name strong"
                ).textContent.trim();


            alert(
                "Edit Resident\n\n" +
                residentName +
                "\n\n" +
                "The edit form will be connected to the database later."
            );

        }
    );

});