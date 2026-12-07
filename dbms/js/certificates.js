// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// CERTIFICATES JAVASCRIPT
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

    var searchInput = document.getElementById('certificateSearch');
    var typeFilter = document.getElementById('certificateTypeFilter');
    var statusFilter = document.getElementById('certificateStatusFilter');
    var tableBody = document.getElementById('certificateTableBody');
    var noResults = document.getElementById('noResults');
    var resultCount = document.getElementById('resultCount');
    var pagination = document.getElementById('certificatePagination');

    var rows = Array.prototype.slice.call(tableBody.querySelectorAll('tr'));

    var pager = BMS.createPager({
        rows: rows,
        paginationElement: pagination,
        countElement: resultCount,
        noResultsElement: noResults,
        noun: 'certificates',
        nounSingular: 'certificate',
        pageSize: 10
    });

    function filterCertificates() {
        var searchValue = searchInput.value.toLowerCase().trim();
        var selectedType = typeFilter.value;
        var selectedStatus = statusFilter.value;

        var matching = rows.filter(function (row) {
            var matchesSearch =
                row.dataset.id.indexOf(searchValue) !== -1 ||
                row.dataset.resident.indexOf(searchValue) !== -1 ||
                row.dataset.purpose.indexOf(searchValue) !== -1;

            var matchesType = selectedType === 'all' || row.dataset.type === selectedType;
            var matchesStatus = selectedStatus === 'all' || row.dataset.status === selectedStatus;

            return matchesSearch && matchesType && matchesStatus;
        });

        pager.update(matching);
    }

    searchInput.addEventListener('input', filterCertificates);
    typeFilter.addEventListener('change', filterCertificates);
    statusFilter.addEventListener('change', filterCertificates);

    filterCertificates();


    // ============================================================
    // ISSUE CERTIFICATE BUTTON (opens the form)
    // ============================================================

    var issueCertificateButton = document.getElementById('issueCertificateButton');

    issueCertificateButton.addEventListener('click', function () {
        BMS.openModal('certificateFormModal');
    });


    // ============================================================
    // ROW BUTTONS: View / Download / Issue
    // ============================================================

    var viewModal = document.getElementById('certificateViewModal');
    var viewSubtitle = document.getElementById('viewSubtitle');
    var viewDownloadButton = document.getElementById('viewDownloadButton');
    var currentPrintUrl = '';

    function openPrintPage(url) {
        window.open(url, '_blank', 'noopener');
    }

    function showDetails(details) {
        var fields = viewModal.querySelectorAll('[data-view]');

        Array.prototype.forEach.call(fields, function (field) {
            var value = details[field.getAttribute('data-view')];
            field.textContent = (value === undefined || value === null || value === '') ? '—' : value;
        });

        viewSubtitle.textContent = details.type + ' • ' + details.resident;
        currentPrintUrl = details.printUrl;
        viewDownloadButton.hidden = details.bucket !== 'Issued';

        BMS.openModal('certificateViewModal');
    }

    viewDownloadButton.addEventListener('click', function () {
        if (currentPrintUrl) {
            openPrintPage(currentPrintUrl);
        }
    });

    function openIssueDialog(details) {
        document.getElementById('issueCertificateId').value = details.id;
        document.getElementById('issueFee').value = details.feeRaw;
        document.getElementById('issueReceipt').value = details.receipt;
        document.getElementById('issueSummary').textContent =
            'Issue ' + details.code + ' (' + details.type + ') for ' + details.resident + '?';

        BMS.openModal('certificateIssueModal');
    }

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
            showDetails(details);
        } else if (button.classList.contains('download-button')) {
            openPrintPage(details.printUrl);
        } else if (button.classList.contains('issue-button')) {
            openIssueDialog(details);
        }
    });

    // ============================================================
    // OPEN THE FORM WHEN COMING FROM A DASHBOARD QUICK ACTION (?new=1)
    // ============================================================

    BMS.openFromQuery('issueCertificateButton');

})();
