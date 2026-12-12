/*
 * CM23 Task 1217: Liga-Auswahl (Kontinent-Reiter -> Land -> Liga).
 * Baut die vom Twig-Makro macros/leaguepicker.twig erzeugte Liste in drei Stufen um.
 * Das Formularfeld (select.lp-league) behält Name und Werte, die Seiten-Logik ändert sich nicht.
 */
(function($) {
	"use strict";

	function readLeagues($league) {
		var leagues = [];
		$league.find("option[data-continent]").each(function() {
			var $o = $(this);
			leagues.push({
				id: String($o.val()),
				name: $.trim($o.text()),
				continent: String($o.data("continent")),
				country: String($o.data("country"))
			});
		});
		return leagues;
	}

	function countriesOf(leagues, continent) {
		var seen = {}, result = [];
		$.each(leagues, function(i, l) {
			if (l.continent === continent && !seen[l.country]) {
				seen[l.country] = true;
				result.push(l.country);
			}
		});
		return result;
	}

	function findLeague(leagues, id) {
		var found = null;
		$.each(leagues, function(i, l) {
			if (l.id === String(id)) { found = l; return false; }
		});
		return found;
	}

	function option(value, text, selected) {
		var $o = $("<option/>").val(value).text(text);
		if (selected) { $o.prop("selected", true); }
		return $o;
	}

	function Picker($root) {
		this.$root = $root;
		this.$tabs = $root.find(".lp-tabs");
		this.$country = $root.find(".lp-country");
		this.$league = $root.find(".lp-league");
		this.$continentField = $root.find(".lp-continent-field");
		this.$cupField = $root.find(".lp-cup-field");
		this.leagues = readLeagues(this.$league);
		this.continent = null;
		this.labelAllCountries = $root.data("label-allcountries");
		this.labelAllLeagues = $root.data("label-allleagues");
	}

	Picker.prototype.firstContinent = function() {
		var $first = this.$tabs.find("a[data-lp-continent]").filter(function() {
			var c = String($(this).data("lp-continent"));
			return c !== "all" && c !== "cup";
		}).first();
		return $first.length ? String($first.data("lp-continent")) : null;
	};

	Picker.prototype.markTab = function(continent, isMine) {
		this.$tabs.find("li").removeClass("active");
		if (isMine) {
			this.$tabs.find("a[data-lp-mine]").parent().addClass("active");
		}
		this.$tabs.find("a[data-lp-continent='" + continent + "']").parent().addClass("active");
	};

	Picker.prototype.setSpecial = function(mode) {
		// mode: "all" oder "cup"
		this.continent = mode;
		this.markTab(mode, false);
		this.$country.hide().empty();
		this.$league.empty().append(option("", this.labelAllLeagues, true)).hide();
		this.$continentField.val("");
		this.$cupField.val(mode === "cup" ? "1" : "");
	};

	Picker.prototype.setContinent = function(continent, country, leagueId) {
		var self = this;
		var countries = countriesOf(this.leagues, continent);
		this.continent = continent;
		this.$cupField.val("");

		this.$country.empty();
		var allowContinentOnly = this.$continentField.length > 0;
		if (country === undefined || country === null) {
			country = allowContinentOnly ? "" : (countries.length ? countries[0] : "");
		}
		if (allowContinentOnly) {
			this.$country.append(option("", this.labelAllCountries, country === ""));
		}
		$.each(countries, function(i, c) {
			self.$country.append(option(c, c, c === country));
		});
		this.$country.show();
		this.setCountry(country, leagueId);
		this.markTab(continent, false);
	};

	Picker.prototype.setCountry = function(country, leagueId) {
		var self = this;
		this.$league.empty().show();

		if (country === "") {
			// ganzer Kontinent (nur wenn die Seite das unterstützt)
			this.$league.append(option("", this.labelAllLeagues, true)).hide();
			this.$continentField.val(this.continent);
			return;
		}

		this.$continentField.val("");
		var first = true;
		$.each(this.leagues, function(i, l) {
			if (l.continent === self.continent && l.country === country) {
				var selected = leagueId ? (l.id === String(leagueId)) : first;
				self.$league.append(option(l.id, l.name, selected));
				first = false;
			}
		});
	};

	Picker.prototype.selectLeague = function(leagueId, isMine) {
		var l = findLeague(this.leagues, leagueId);
		if (!l) { return false; }
		this.setContinent(l.continent, l.country, l.id);
		this.markTab(l.continent, isMine);
		return true;
	};

	Picker.prototype.submit = function() {
		if (String(this.$root.data("autosubmit")) !== "1") { return; }
		var $form = this.$root.closest("form");
		var $button = $form.find(".ajaxSubmit").first();
		if ($button.length) {
			$button.trigger("click");
		} else {
			$form.trigger("submit");
		}
	};

	Picker.prototype.init = function() {
		var selected = String(this.$league.val() || "");
		var $mine = this.$tabs.find("a[data-lp-mine]");
		var mineId = $mine.length ? String($mine.data("lp-mine")) : "";
		var continentValue = String(this.$continentField.val() || "");

		if (this.$cupField.length && this.$cupField.val() === "1") {
			this.setSpecial("cup");
		} else if (selected !== "" && this.selectLeague(selected, selected === mineId)) {
			// vorausgewählte Liga
		} else if (continentValue !== "" && countriesOf(this.leagues, continentValue).length) {
			this.setContinent(continentValue, "");
		} else if (this.$tabs.find("a[data-lp-continent='all']").length) {
			this.setSpecial("all");
		} else if (mineId && this.selectLeague(mineId, true)) {
			// eigene Liga als Startpunkt
		} else if (this.firstContinent() !== null) {
			this.setContinent(this.firstContinent());
		}
		this.$root.addClass("lp-ready");
	};

	function getPicker($el) {
		var $root = $el.closest(".league-picker");
		var picker = $root.data("lpPicker");
		if (!picker) {
			picker = new Picker($root);
			$root.data("lpPicker", picker);
			picker.init();
		}
		return picker;
	}

	function initAll() {
		$(".league-picker").not(".lp-ready").each(function() {
			getPicker($(this));
		});
	}

	$(document).on("click", ".league-picker a[data-lp-continent]", function(e) {
		e.preventDefault();
		var picker = getPicker($(this));
		var continent = String($(this).data("lp-continent"));
		if (continent === "all" || continent === "cup") {
			picker.setSpecial(continent);
			picker.submit();
			return;
		}
		picker.setContinent(continent);
		if (picker.$continentField.length) {
			picker.submit();
		}
	});

	$(document).on("click", ".league-picker a[data-lp-mine]", function(e) {
		e.preventDefault();
		var picker = getPicker($(this));
		if (picker.selectLeague($(this).data("lp-mine"), true)) {
			picker.submit();
		}
	});

	$(document).on("change", ".league-picker .lp-country", function() {
		var picker = getPicker($(this));
		picker.setCountry(String($(this).val()));
		picker.markTab(picker.continent, false);
		picker.submit();
	});

	$(document).on("change", ".league-picker .lp-league", function() {
		var picker = getPicker($(this));
		var $mine = picker.$tabs.find("a[data-lp-mine]");
		picker.markTab(picker.continent, $mine.length && String($mine.data("lp-mine")) === String($(this).val()));
		picker.submit();
	});

	$(initAll);
	$(document).ajaxComplete(function() {
		setTimeout(initAll, 0);
	});
})(jQuery);
