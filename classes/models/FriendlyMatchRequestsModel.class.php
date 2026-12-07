<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.
  CM23 Task 1117b | 17.11.2026 | Freundschaftsspiele (Profis)

******************************************************/

class FriendlyMatchRequestsModel implements IModel {
	private $_db;
	private $_i18n;
	private $_websoccer;

	public function __construct($db, $i18n, $websoccer) {
		$this->_db = $db;
		$this->_i18n = $i18n;
		$this->_websoccer = $websoccer;
	}

	public function renderView() {
		return FriendlyMatchDataService::isEnabled($this->_websoccer);
	}

	public function getTemplateParameters() {
		FriendlyMatchDataService::deleteInvalidOpenRequests($this->_websoccer, $this->_db);

		$count = FriendlyMatchDataService::countRequests($this->_websoccer, $this->_db);
		$eps = $this->_websoccer->getConfig("entries_per_page");
		$paginator = new Paginator($count, $eps, $this->_websoccer);
		$requests = FriendlyMatchDataService::getRequests($this->_websoccer, $this->_db, $paginator->getFirstIndex(), $eps);

		return array(
			"requests" => $requests,
			"paginator" => $paginator,
			"max_per_week" => FriendlyMatchDataService::getMaxPerWeek($this->_websoccer),
			"guest_share" => FriendlyMatchDataService::getGuestIncomeSharePercent($this->_websoccer)
		);
	}
}

?>
