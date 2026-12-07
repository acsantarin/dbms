// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// DOCUMENT MANAGEMENT JAVASCRIPT
//
// Needs js/records-ui.js (loaded before this file) for the dialogs,
// the searchable resident box and the page numbers.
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

    var pageInfo = window.BMS_DOCUMENT_PAGE || {};


    // ============================================================
    // SEARCH / FILTER / PAGE NUMBERS
    // ============================================================

    var searchInput = document.getElementById('documentSearch');
    var categoryFilter = document.getElementById('categoryFilter');
    var typeFilter = document.getElementById('typeFilter');
    var statusFilter = document.getElementById('statusFilter');
    var tableBody = document.getElementById('documentTableBody');
    var noResults = document.getElementById('noResults');
    var resultCount = document.getElementById('resultCount');
    var pagination = document.getElementById('documentPagination');

    var rows = Array.prototype.slice.call(tableBody.querySelectorAll('tr'));

    var pager = BMS.createPager({
        rows: rows,
        paginationElement: pagination,
        countElement: resultCount,
        noResultsElement: noResults,
        noun: 'documents',
        nounSingular: 'document',
        pageSize: 10
    });

    function filterDocuments() {
        var searchValue = searchInput.value.toLowerCase().trim();
        var selectedCategory = categoryFilter.value;
        var selectedType = typeFilter.value;
        var selectedStatus = statusFilter.value;

        var matching = rows.filter(function (row) {
            var matchesSearch =
                row.dataset.id.indexOf(searchValue) !== -1 ||
                row.dataset.resident.indexOf(searchValue) !== -1 ||
                row.dataset.residentId.indexOf(searchValue) !== -1 ||
                row.dataset.file.indexOf(searchValue) !== -1;

            var matchesCategory = selectedCategory === 'all' || row.dataset.category === selectedCategory;
            var matchesType = selectedType === 'all' || row.dataset.type === selectedType;
            var matchesStatus = selectedStatus === 'all' || row.dataset.status === selectedStatus;

            return matchesSearch && matchesCategory && matchesType && matchesStatus;
        });

        pager.update(matching);
    }

    searchInput.addEventListener('input', filterDocuments);
    categoryFilter.addEventListener('change', filterDocuments);
    typeFilter.addEventListener('change', filterDocuments);
    statusFilter.addEventListener('change', filterDocuments);

    filterDocuments();


    // ============================================================
    // UPLOAD DOCUMENT
    // ============================================================

    var uploadButton = document.getElementById('uploadDocumentButton');
    var typeSelect = document.getElementById('documentType');
    var categoryInput = document.getElementById('documentCategory');
    var fileInput = document.getElementById('documentFile');

    uploadButton.addEventListener('click', function () {
        BMS.openModal('documentFormModal');
    });

    // The category follows the document type.
    function updateCategory() {
        var option = typeSelect.options[typeSelect.selectedIndex];
        categoryInput.value = option && option.getAttribute('data-category') ? option.getAttribute('data-category') : '';
    }

    typeSelect.addEventListener('change', updateCategory);
    updateCategory();

    // Quick checks before the file is sent (the server checks everything again).
    fileInput.addEventListener('change', function () {
        fileInput.setCustomValidity('');

        var file = fileInput.files && fileInput.files[0];
        if (!file) {
            return;
        }

        var message = '';
        if (!/\.(pdf|jpe?g|png)$/i.test(file.name)) {
            message = 'Only PDF, JPG or PNG files are accepted.';
        } else if (file.size === 0) {
            message = 'The file is empty.';
        } else if (file.size > 10 * 1024 * 1024) {
            message = 'The file is too large. The limit is 10 MB.';
        }

        if (message) {
            fileInput.setCustomValidity(message);
            fileInput.reportValidity();
        }
    });


    // ============================================================
    // VIEW DOCUMENT
    // ============================================================

    var viewModal = document.getElementById('documentViewModal');
    var viewSubtitle = document.getElementById('viewSubtitle');
    var preview = document.getElementById('documentPreview');
    var viewOpenButton = document.getElementById('viewOpenButton');
    var verifyForm = document.getElementById('verifyForm');
    var verifyDocumentId = document.getElementById('verifyDocumentId');
    var currentViewUrl = '';

    function openInNewTab(url) {
        window.open(url, '_blank', 'noopener');
    }

    function clearPreview() {
        preview.innerHTML = '';
        preview.hidden = true;
        preview.classList.remove('pdf-preview');
    }

    function showDetails(details) {
        Array.prototype.forEach.call(viewModal.querySelectorAll('[data-view]'), function (field) {
            var value = details[field.getAttribute('data-view')];
            field.textContent = (value === undefined || value === null || value === '') ? '—' : value;
        });

        viewSubtitle.textContent = details.type + ' • ' + details.resident;
        currentViewUrl = details.viewUrl;

        clearPreview();

        if (details.previewKind === 'image') {
            var image = document.createElement('img');
            image.src = details.viewUrl;
            image.alt = 'Preview of ' + details.fileName;
            preview.appendChild(image);
            preview.hidden = false;
        } else if (details.previewKind === 'pdf') {
            var frame = document.createElement('iframe');
            frame.src = details.viewUrl;
            frame.title = 'Preview of ' + details.fileName;
            preview.appendChild(frame);
            preview.classList.add('pdf-preview');
            preview.hidden = false;
        }

        // "Mark as Verified" is only offered while the document waits for review.
        verifyDocumentId.value = details.id;
        verifyForm.hidden = details.status !== 'Pending Review';

        BMS.openModal('documentViewModal');
    }

    viewModal.addEventListener('bms-modal-close', clearPreview);

    viewOpenButton.addEventListener('click', function () {
        if (currentViewUrl) {
            openInNewTab(currentViewUrl);
        }
    });


    // ============================================================
    // EMAIL DOCUMENT
    // ============================================================

    var emailTo = document.getElementById('emailTo');
    var emailToHint = document.getElementById('emailToHint');
    var emailSubject = document.getElementById('emailSubject');
    var emailMessage = document.getElementById('emailMessage');
    var emailAttachment = document.getElementById('emailAttachment');
    var emailSubtitle = document.getElementById('emailSubtitle');
    var emailDocumentId = document.getElementById('emailDocumentId');
    var defaultHint = emailToHint.textContent;

    function openEmailDialog(details) {
        var hasResident = details.resident && details.resident !== '—';

        emailDocumentId.value = details.id;
        emailSubtitle.textContent = details.code + ' • ' + details.fileName;

        emailTo.value = details.residentEmail || '';
        emailToHint.textContent = details.residentEmail
            ? 'Filled in with the resident’s email address. You can change it.'
            : defaultHint;

        emailSubject.value = hasResident ? details.type + ' - ' + details.resident : details.type;

        emailMessage.value =
            'Good day,\n\n' +
            'Please find the attached ' + details.type + (hasResident ? ' of ' + details.resident : '') +
            ' from ' + (pageInfo.barangay || 'the Barangay') + '.\n\n' +
            'Thank you.';

        emailAttachment.textContent = 'Attachment: ' + details.fileName + ' (' + details.fileSize + ')';

        BMS.openModal('documentEmailModal');
    }


    // ============================================================
    // ROW BUTTONS: View / Download / Email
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
            showDetails(details);
        } else if (button.classList.contains('download-button')) {
            openInNewTab(details.downloadUrl);
        } else if (button.classList.contains('email-button')) {
            openEmailDialog(details);
        }
    });

    // ============================================================
    // OPEN THE FORM WHEN COMING FROM A DASHBOARD QUICK ACTION (?new=1)
    // ============================================================

    BMS.openFromQuery('uploadDocumentButton');

})();
