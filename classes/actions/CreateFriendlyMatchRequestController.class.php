<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.
  CM23 Task 1117b | 17.11.2026 | Freundschaftsspiele (Profis)

******************************************************/

class CreateFriendlyMatchRequestController implements IActionController {
	private $_i18n;
	private $_websoccer;
	private $_db;

	public function __construct(I18n $i18n, WebSoccer $websoccer, DbConnection $db) {
		$this->_i18n = $i18n;
		$this->_websoccer = $websoccer;
		$this->_db = $db;
	}

	public function executeAction($parameters) {
		if (!FriendlyMatchDataService::isEnabled($this->_websoccer)) {
			return NULL;
		}

		$clubId = $this->_websoccer->getUser()->getClubId($this->_websoccer, $this->_db);
		if ($clubId < 1) {
			throw new Exception($this->_i18n->getMessage("error_action_required_team"));
		}

		try {
			FriendlyMatchDataService::createRequest($this->_websoccer, $this->_db, $clubId, (int) $parameters["matchdate"], FALSE);
			$this->_websoccer->addFrontMessage(new FrontMessage(MESSAGE_TYPE_SUCCESS,
				$this->_i18n->getMessage("friendly_create_success"), ""));
			return "friendly-matchrequests";
		} catch (Exception $e) {
			throw new Exception($this->_i18n->getMessage($e->getMessage()));
		}
	}
}

?>
