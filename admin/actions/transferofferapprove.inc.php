<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.

  OpenWebSoccer-Sim is free software: you can redistribute it 
  and/or modify it under the terms of the 
  GNU Lesser General Public License 
  as published by the Free Software Foundation, either version 3 of
  the License, or any later version.

  OpenWebSoccer-Sim is distributed in the hope that it will be
  useful, but WITHOUT ANY WARRANTY; without even the implied
  warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. 
  See the GNU Lesser General Public License for more details.

  You should have received a copy of the GNU Lesser General Public 
  License along with OpenWebSoccer-Sim.  
  If not, see <http://www.gnu.org/licenses/>.

******************************************************/

// rules might be violated since the offer has been accepted (CM23 Task 1216)
$result = $db->querySelect('*', $website->getConfig('db_prefix') . '_transfer_offer', 'id = %d', (int) $website->getRequestParameter('id'), 1);
$offerToApprove = $result->fetch_array();
$result->free();
if ($offerToApprove && DirectTransfersDataService::getTransferObstacle($website, $db, $offerToApprove) !== null) {
	echo createErrorMessage($i18n->getMessage('alert_error_title'), $i18n->getMessage('transferoffer_approval_not_allowed'));
	return;
}

// execute transfer
$executed = DirectTransfersDataService::executeTransferFromOffer($website, $db, $website->getRequestParameter('id'));
if (!$executed) {
	echo createErrorMessage($i18n->getMessage('alert_error_title'), $i18n->getMessage('transferoffers_offer_cancellation_notfound'));
	return;
}

// remove pending state
$db->queryUpdate(array('admin_approval_pending' => '0'), $website->getConfig('db_prefix') . '_transfer_offer',
		'id = %d', $website->getRequestParameter('id'));

// create success message
echo createSuccessMessage($i18n->getMessage('transferoffer_approval_success'), '');

?>