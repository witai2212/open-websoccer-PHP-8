<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.
  CM23 Task 1117b | 17.11.2026 | Freundschaftsspiele (Profis)

******************************************************/

class FriendlyMatchRequestsCreateModel implements IModel {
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
		$clubId = $this->_websoccer->getUser()->getClubId($this->_websoccer, $this->_db);
		$dateOptions = ($clubId > 0) ? FriendlyMatchDataService::getDateOptions($this->_websoccer, $this->_db, $clubId) : array();
		return array("dateOptions" => $dateOptions);
	}
}

?>
