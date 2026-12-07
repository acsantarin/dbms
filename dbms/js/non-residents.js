// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// NON-RESIDENTS JAVASCRIPT
//
// Needs js/records-ui.js (loaded before this file) for the dialogs
// and the page numbers.
// ============================================================

(function () {
    'use strict';


    // ============================================================
    // MOBILE SIDEBAR
    // ============================================================

    var sidebar = document.getElementById('sidebar');
    var menuButton = document.getElementById('menuButton');

    if (sidebar && menuButton) {
        menuButton.addEventListener('click', function () {
            sidebar.classList.toggle('show');
        });
    }

    if (!window.BMS) {
        return;
    }


    // ============================================================
    // SEARCH / FILTER / PAGE NUMBERS
    // ============================================================

    var searchInput = document.getElementById('nonResidentSearch');
    var civilStatusFilter = document.getElementById('civilStatusFilter');
    var ageFilter = document.getElementById('ageFilter');
    var tableBody = document.getElementById('nonResidentTableBody');
    var noResults = document.getElementById('noResults');
    var resultCount = document.getElementById('resultCount');
    var pagination = document.getElementById('nonResidentPagination');

    var rows = Array.prototype.slice.call(tableBody.querySelectorAll('tr'));

    var pager = BMS.createPager({
        rows: rows,
        paginationElement: pagination,
        countElement: resultCount,
        noResultsElement: noResults,
        noun: 'non-residents',
        nounSingular: 'non-resident',
        pageSize: 10
    });

    function filterNonResidents() {
        var searchValue = searchInput.value.toLowerCase().trim();
        var selectedCivil = civilStatusFilter.value;
        var selectedAge = ageFilter.value;

        var matching = rows.filter(function (row) {
            var age = parseInt(row.dataset.age, 10);

            var matchesSearch =
                row.dataset.id.indexOf(searchValue) !== -1 ||
                row.dataset.name.indexOf(searchValue) !== -1 ||
                row.dataset.address.indexOf(searchValue) !== -1 ||
                row.dataset.contact.indexOf(searchValue) !== -1;

            var matchesCivil = selectedCivil === 'all' || row.dataset.civil === selectedCivil;

            var matchesAge = true;
            if (selectedAge === 'senior') {
                matchesAge = age >= 60;
            } else if (selectedAge === 'adult') {
                matchesAge = age >= 18 && age < 60;
            } else if (selectedAge === 'minor') {
                matchesAge = age < 18;
            }

            return matchesSearch && matchesCivil && matchesAge;
        });

        pager.update(matching);
    }

    searchInput.addEventListener('input', filterNonResidents);
    civilStatusFilter.addEventListener('change', filterNonResidents);
    ageFilter.addEventListener('change', filterNonResidents);

    filterNonResidents();


    // ============================================================
    // ADD / EDIT FORM
    // ============================================================

    var form = document.getElementById('nonResidentForm');
    var formAction = document.getElementById('formAction');
    var formRecordId = document.getElementById('formRecordId');
    var formTitle = document.getElementById('nonResidentFormTitle');
    var formSubtitle = document.getElementById('nonResidentFormSubtitle');
    var submitButton = document.getElementById('nrSubmitButton');
    var statusField = document.getElementById('nrStatusField');

    // details key -> form field id
    var fieldIds = {
        firstName: 'nrFirstName',
        middleName: 'nrMiddleName',
        lastName: 'nrLastName',
        suffix: 'nrSuffix',
        sex: 'nrSex',
        birthDate: 'nrBirthDate',
        civil: 'nrCivilStatus',
        contact: 'nrContact',
        address: 'nrAddress',
        purpose: 'nrPurpose',
        status: 'nrStatus',
        notes: 'nrNotes'
    };

    function fillForm(values) {
        Object.keys(fieldIds).forEach(function (key) {
            var field = document.getElementById(fieldIds[key]);
            if (field) {
                field.value = values[key] === undefined || values[key] === null ? '' : values[key];
            }
        });

        // Old error messages belong to an earlier attempt.
        Array.prototype.forEach.call(form.querySelectorAll('.bms-alert'), function (alert) {
            alert.remove();
        });
    }

    document.getElementById('addNonResidentButton').addEventListener('click', function () {
        fillForm({ status: 'Currently Staying' });

        formAction.value = 'create_non_resident';
        formRecordId.value = '';
        formTitle.textContent = 'Add Non-Resident';
        formSubtitle.textContent = 'Fill in the details below. The record is saved to the database.';
        submitButton.textContent = 'Save Non-Resident';
        statusField.hidden = true;

        BMS.openModal('nonResidentFormModal');
    });

    function openEditForm(details) {
        fillForm(details);

        formAction.value = 'update_non_resident';
        formRecordId.value = details.id;
        formTitle.textContent = 'Edit Non-Resident';
        formSubtitle.textContent = details.code + ' • ' + details.fullName;
        submitButton.textContent = 'Save Changes';
        statusField.hidden = false;

        BMS.openModal('nonResidentFormModal');
    }


    // ============================================================
    // VIEW
    // ============================================================

    var viewModal = document.getElementById('nonResidentViewModal');
    var viewSubtitle = document.getElementById('viewSubtitle');

    function showProfile(details) {
        Array.prototype.forEach.call(viewModal.querySelectorAll('[data-view]'), function (field) {
            var value = details[field.getAttribute('data-view')];
            field.textContent = (value === undefined || value === null || value === '') ? '—' : value;
        });

        viewSubtitle.textContent = details.code + ' • ' + details.fullName;

        BMS.openModal('nonResidentViewModal');
    }


    // ============================================================
    // ROW BUTTONS: View / Edit
    // ============================================================

    tableBody.addEventListener('click', function (event) {
        var button = event.target.closest('button.action-button');

        if (!button) {
            return;
        }

        var row = button.closest('tr');
        var details;

        try {
            details = JSON.parse(row.getAttribute('data-details') || '{}');
        } catch (error) {
            return;
        }

        if (button.classList.contains('view-button')) {
            showProfile(details);
        } else if (button.classList.contains('edit-button')) {
            openEditForm(details);
        }
    });

    // ============================================================
    // OPEN THE FORM WHEN COMING FROM A DASHBOARD QUICK ACTION (?new=1)
    // ============================================================

    BMS.openFromQuery('addNonResidentButton');

})();
