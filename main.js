// Bella Vista - Main JavaScript

document.addEventListener("DOMContentLoaded", function () {

    // Navbar shadow effect when scrolling
    const navbar = document.querySelector(".navbar");

    window.addEventListener("scroll", function () {
        if (window.scrollY > 50) {
            navbar.style.boxShadow = "0 4px 15px rgba(47, 53, 63, 0.15)";
        } else {
            navbar.style.boxShadow = "0 2px 12px rgba(47, 53, 63, 0.08)";
        }
    });

    // Smooth scrolling for section links
    const sectionLinks = document.querySelectorAll('a[href^="#"]');

    sectionLinks.forEach(function (link) {
        link.addEventListener("click", function (event) {
            const target = document.querySelector(link.getAttribute("href"));

            if (target) {
                event.preventDefault();

                target.scrollIntoView({
                    behavior: "smooth"
                });
            }
        });
    });

});

// AUTOMATIC TABLE CATEGORY
document.addEventListener("DOMContentLoaded", function () {
    const guestsInput = document.getElementById("guests");
    const tableCategory = document.getElementById("tableCategory");

    if (guestsInput && tableCategory) {
        guestsInput.addEventListener("input", function () {
            const guests = parseInt(this.value);

            if (this.value === "") {
                tableCategory.textContent =
                    "Your table category will be determined by guest count.";
            } else if (guests >= 2 && guests <= 4) {
                tableCategory.textContent =
                    "Standard Table (S1-S4) | No reservation fee | ₱1,000 minimum food order.";
            } else if (guests >= 5 && guests <= 8) {
                tableCategory.textContent =
                    "Family Table (F1-F3) | ₱500 reservation fee (consumable).";
            } else if (guests >= 9 && guests <= 15) {
                tableCategory.textContent =
                    "VIP Room | ₱2,500 reservation fee (fully consumable).";
            } else if (guests >= 16 && guests <= 20) {
                const fee = 2500 + ((guests - 15) * 300);

                tableCategory.textContent =
                    "VIP Room | ₱" + fee.toLocaleString("en-PH") +
                    " reservation fee (fully consumable).";
            } else {
                tableCategory.textContent =
                    "Please enter a number of guests between 2 and 20.";
            }
        });
    }
});

// RESERVATION FORM VALIDATION
document.addEventListener("DOMContentLoaded", function () {
    const reservationDate = document.getElementById("reservation_date");
    const timeSlot = document.getElementById("time_slot");
    const guests = document.getElementById("guests");
    const reservationForm = document.getElementById("reservationForm");

    if (reservationDate) {
        const today = new Date();
        const localToday = new Date(
            today.getTime() - today.getTimezoneOffset() * 60000
        ).toISOString().split("T")[0];

        reservationDate.min = localToday;

        reservationDate.addEventListener("change", function () {
            if (!this.value) return;

            const [year, month, day] = this.value.split("-").map(Number);

            const selectedDate = new Date(year, month - 1, day);

            console.log("RAW INPUT VALUE:", this.value);
            console.log("PARSED DATE:", selectedDate);
            console.log("DAY NUMBER:", selectedDate.getDay());

            console.log("Selected date:", this.value);
            console.log("Day number:", selectedDate.getDay());

            if (selectedDate.getDay() === 1) {
                console.log("MONDAY VALIDATION TRIGGERED");
                alert("Sorry, Bella Vista is closed every Monday.");
                this.value = "";
            } else {
                console.log("VALID DATE:", this.value);
            }
        });
    }

    if (reservationForm) {
        reservationForm.addEventListener("submit", function (event) {
            const guestCount = parseInt(guests.value);

            if (!timeSlot.value) {
                event.preventDefault();
                alert("Please select a reservation time slot.");
            } else if (!guestCount || guestCount < 2 || guestCount > 20) {
                event.preventDefault();
                alert("Please enter between 2 and 20 guests.");
            }
        });
    }
});

// CHECK AVAILABLE RESERVATION SLOTS
document.addEventListener("DOMContentLoaded", function () {
    const reservationDate = document.getElementById("reservation_date");
    const guests = document.getElementById("guests");
    const timeSlot = document.getElementById("time_slot");
    const message = document.getElementById("availabilityMessage");

    if (!reservationDate || !guests || !timeSlot || !message) {
        return;
    }

    async function checkAvailability() {
        const date = reservationDate.value;
        const guestCount = guests.value;

        timeSlot.innerHTML =
            '<option value="">Select a time slot</option>';

        if (!date || !guestCount || guestCount < 2 || guestCount > 20) {
            message.textContent =
                "Select a valid reservation date and guest count.";
            return;
        }

        message.textContent = "Checking available time slots...";

        try {
            const response = await fetch(
                "api/available-slots.php?date=" +
                encodeURIComponent(date) +
                "&guests=" +
                encodeURIComponent(guestCount)
            );

            const data = await response.json();

            if (!response.ok || !data.success) {
                message.textContent =
                    data.message || "Unable to check availability.";
                return;
            }

            let availableCount = 0;

            data.slots.forEach(function (slot) {
                const option = document.createElement("option");

                option.value = slot.start;
                option.textContent =
                    slot.start + " - " + slot.end;

                if (!slot.available) {
                    option.disabled = true;
                    option.textContent += " (Fully Booked)";
                } else {
                    availableCount++;
                }

                timeSlot.appendChild(option);
            });

            if (availableCount === 0) {
                message.textContent =
                    "Sorry, no tables are available for this date.";
            } else {
                message.textContent =
                    availableCount + " time slot(s) available.";
            }

        } catch (error) {
            message.textContent =
                "Unable to check availability. Please try again.";
        }
    }

    reservationDate.addEventListener("change", checkAvailability);
    guests.addEventListener("input", checkAvailability);
});

console.log("BELLA VISTA JAVASCRIPT IS WORKING");