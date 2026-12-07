// =========================================================
// BARANGAY MANAGEMENT SYSTEM
// LOGIN PAGE JAVASCRIPT
// =========================================================

const passwordInput = document.getElementById("password");
const passwordToggle = document.getElementById("passwordToggle");

// Show / hide password.
if (passwordInput && passwordToggle) {
    passwordToggle.addEventListener("click", function () {
        if (passwordInput.type === "password") {
            passwordInput.type = "text";
            passwordToggle.textContent = "🙈";
            passwordToggle.setAttribute("aria-label", "Hide password");
        } else {
            passwordInput.type = "password";
            passwordToggle.textContent = "👁";
            passwordToggle.setAttribute("aria-label", "Show password");
        }
    });
}

// Do not intercept the login form submission here.
// index.php handles authentication using PHP + MySQL.
