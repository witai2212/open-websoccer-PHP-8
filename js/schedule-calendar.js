/* CM23 | Spielplan als Kalender: Kategorien ein-/ausblenden (Auswahl wird im Browser gemerkt) */
(function() {
	"use strict";

	var STORAGE_KEY = "cm23_schedcal_hidden";

	function readHidden() {
		try {
			var stored = JSON.parse(window.localStorage.getItem(STORAGE_KEY));
			return Array.isArray(stored) ? stored : [];
		} catch (e) {
			return [];
		}
	}

	function writeHidden(hidden) {
		try {
			window.localStorage.setItem(STORAGE_KEY, JSON.stringify(hidden));
		} catch (e) {
			// Speicher nicht verfuegbar: Auswahl gilt nur fuer diese Seite
		}
	}

	function init() {
		var root = document.getElementById("schedcal");
		if (!root) {
			return;
		}
		var hidden = readHidden();
		var chips = root.querySelectorAll(".schedcal-chip");

		function apply() {
			Array.prototype.forEach.call(chips, function(chip) {
				var category = chip.getAttribute("data-category");
				var isHidden = hidden.indexOf(category) >= 0;
				chip.setAttribute("aria-pressed", isHidden ? "false" : "true");
				Array.prototype.forEach.call(root.querySelectorAll(".schedcal-grid .schedcal-" + category), function(item) {
					item.classList.toggle("schedcal-hidden", isHidden);
				});
			});
			// Tage ohne sichtbaren Eintrag fallen in der schmalen Ansicht weg (heute bleibt)
			Array.prototype.forEach.call(root.querySelectorAll(".schedcal-grid td"), function(cell) {
				var visible = cell.querySelector(".schedcal-event:not(.schedcal-hidden), .schedcal-hints:not(.schedcal-hidden)");
				cell.classList.toggle("schedcal-blank", !visible && !cell.classList.contains("schedcal-today"));
			});
		}

		Array.prototype.forEach.call(chips, function(chip) {
			chip.addEventListener("click", function() {
				var category = chip.getAttribute("data-category");
				var index = hidden.indexOf(category);
				if (index >= 0) {
					hidden.splice(index, 1);
				} else {
					hidden.push(category);
				}
				writeHidden(hidden);
				apply();
			});
		});
		apply();
	}

	if (document.readyState === "loading") {
		document.addEventListener("DOMContentLoaded", init);
	} else {
		init();
	}
})();
