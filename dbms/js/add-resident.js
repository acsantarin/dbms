/*
 * Resident registration page interactions.
 * IMPORTANT: This script intentionally does not intercept form submission.
 * The form must submit normally to add_resident.php so PHP can save the
 * resident record into MySQL. Do not add a demo alert to the submit event.
 */
document.addEventListener('DOMContentLoaded', () => {
    const birthDateInput = document.getElementById('birth_date');
    const ageInput = document.getElementById('age');
    const pictureInput = document.getElementById('profile_picture');
    const profilePreview = document.getElementById('profilePreview');
    const picturePlaceholder = document.getElementById('picturePlaceholder');
    const residentForm = document.getElementById('residentForm');
    const menuButton = document.getElementById('menuButton');
    const sidebar = document.getElementById('sidebar');

    function calculateAge(dateValue) {
        if (!dateValue) return '';
        const birthDate = new Date(`${dateValue}T00:00:00`);
        if (Number.isNaN(birthDate.getTime())) return '';

        const today = new Date();
        let age = today.getFullYear() - birthDate.getFullYear();
        const monthDifference = today.getMonth() - birthDate.getMonth();
        if (monthDifference < 0 || (
            monthDifference === 0 && today.getDate() < birthDate.getDate()
        )) {
            age -= 1;
        }
        return age < 0 ? '' : String(age);
    }

    function updateAge() {
        if (birthDateInput && ageInput) {
            ageInput.value = calculateAge(birthDateInput.value);
        }
    }

    if (birthDateInput && ageInput) {
        birthDateInput.addEventListener('input', updateAge);
        birthDateInput.addEventListener('change', updateAge);
        updateAge();

        // Prevent selecting a future birth date in the browser UI.
        const today = new Date();
        const localToday = [
            today.getFullYear(),
            String(today.getMonth() + 1).padStart(2, '0'),
            String(today.getDate()).padStart(2, '0')
        ].join('-');
        birthDateInput.max = localToday;
    }

    function clearPicturePreview() {
        if (profilePreview) {
            profilePreview.removeAttribute('src');
            profilePreview.style.display = 'none';
        }
        if (picturePlaceholder) {
            picturePlaceholder.style.display = '';
        }
    }

    if (pictureInput) {
        pictureInput.addEventListener('change', () => {
            const file = pictureInput.files && pictureInput.files[0];
            if (!file) {
                clearPicturePreview();
                return;
            }

            const allowedTypes = ['image/jpeg', 'image/png'];
            if (!allowedTypes.includes(file.type)) {
                alert('Please choose a JPG or PNG image.');
                pictureInput.value = '';
                clearPicturePreview();
                return;
            }

            if (file.size > 5 * 1024 * 1024) {
                alert('The profile picture must be 5 MB or smaller.');
                pictureInput.value = '';
                clearPicturePreview();
                return;
            }

            if (profilePreview) {
                const reader = new FileReader();
                reader.onload = (event) => {
                    profilePreview.src = event.target.result;
                    profilePreview.style.display = 'block';
                    if (picturePlaceholder) picturePlaceholder.style.display = 'none';
                };
                reader.readAsDataURL(file);
            }
        });
    } else {
        clearPicturePreview();
    }

    if (residentForm) {
        residentForm.addEventListener('reset', () => {
            window.setTimeout(() => {
                updateAge();
                clearPicturePreview();
            }, 0);
        });

        // Do not prevent the default submit. PHP must receive the POST request.
        // There is intentionally no submit handler or demo registration alert.
    }

    if (menuButton && sidebar) {
        menuButton.addEventListener('click', () => {
            sidebar.classList.toggle('active');
            const isExpanded = sidebar.classList.contains('active');
            menuButton.setAttribute('aria-expanded', String(isExpanded));
        });
    }
});
