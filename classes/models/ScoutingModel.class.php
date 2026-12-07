<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.

  OpenWebSoccer-Sim is free software: you can redistribute it
  and/or modify it under the terms of the
  GNU Lesser General Public License as published by the Free Software Foundation,
  either version 3 of the License, or any later version.

******************************************************/

/*
 * Revision 2 - 2026-08-24
 * Task 1000: Scout-Kompetenz nach dem ersten vollständig abgelaufenen Vertrag dauerhaft sichtbar.
 */

/**
 * Provides data for the scouting department page.
 */
class ScoutingModel implements IModel {
    private $_db;
    private $_i18n;
    private $_websoccer;

    public function __construct($db, $i18n, $websoccer) {
        $this->_db = $db;
        $this->_i18n = $i18n;
        $this->_websoccer = $websoccer;
    }

    public function renderView() {
        return TRUE;
    }

    public function getTemplateParameters() {
        $user = $this->_websoccer->getUser();
        $teamId = $user->getClubId($this->_websoccer, $this->_db);

        if ($teamId < 1) {
            return array(
                'team_id' => 0,
                'team_budget' => 0,
                'department' => array(),
                'next_department_level' => array(),
                'team_scouts' => array(),
                'free_scouts' => array(),
                'camp_locations' => array(),
                'team_camps' => array(),
                'open_proposals' => array(),
                'can_hire' => 0,
                'active_camps_count' => 0,
                'max_camps' => 0,
                'position_options' => self::getPositionOptions()
            );
        }

        $department = ScoutingDataService::getDepartment($this->_websoccer, $this->_db, $teamId);
        $nextLevel = array();
        if ($department && isset($department['level'])) {
            $nextLevel = ScoutingDataService::getNextDepartmentLevel($this->_websoccer, $this->_db, (int) $department['level']);
        } else {
            $nextLevel = ScoutingDataService::getDepartmentLevel($this->_websoccer, $this->_db, 1);
        }

        $teamScouts = $this->addScoutExpertiseVisibility(
            ScoutingDataService::getTeamScouts($this->_websoccer, $this->_db, $teamId),
            (int) $user->id
        );
        $freeScouts = $this->addScoutExpertiseVisibility(
            ScoutingDataService::getAvailableScouts($this->_websoccer, $this->_db),
            (int) $user->id
        );
        $coveredSpecialities = array();
        foreach ($teamScouts as $teamScout) {
            if (isset($teamScout['speciality']) && strlen($teamScout['speciality'])) {
                $coveredSpecialities[$teamScout['speciality']] = TRUE;
            }
        }
        foreach ($freeScouts as $freeScoutIndex => $freeScout) {
            $speciality = (isset($freeScout['speciality'])) ? $freeScout['speciality'] : '';
            $freeScouts[$freeScoutIndex]['speciality_taken'] = (isset($coveredSpecialities[$speciality])) ? 1 : 0;
        }
        $campLocations = ScoutingDataService::getAvailableCampLocations($this->_websoccer, $this->_db, $teamId);
        $teamCamps = ScoutingDataService::getTeamCamps($this->_websoccer, $this->_db, $teamId);
        $openProposals = ScoutingDataService::getTeamProposals($this->_websoccer, $this->_db, $teamId, 'open');

        return array(
            'team_id' => $teamId,
            'team_budget' => ScoutingDataService::getTeamBudget($this->_websoccer, $this->_db, $teamId),
            'department' => $department,
            'next_department_level' => $nextLevel,
            'team_scouts' => $teamScouts,
            'free_scouts' => $freeScouts,
            'camp_locations' => $campLocations,
            'team_camps' => $teamCamps,
            'open_proposals' => $openProposals,
            'can_hire' => ScoutingDataService::checkHiredScoutsByTeam($this->_websoccer, $this->_db, $teamId),
            'active_camps_count' => ScoutingDataService::countActiveTeamCamps($this->_websoccer, $this->_db, $teamId),
            'max_camps' => ScoutingDataService::getMaxCampsForTeam($this->_websoccer, $this->_db, $teamId),
            'position_options' => self::getPositionOptions()
        );
    }

    private function addScoutExpertiseVisibility($scouts, $userId) {
        $prefix = $this->_websoccer->getConfig('db_prefix') . '_';

        foreach ($scouts as $index => $scout) {
            $scouts[$index]['expertise_known'] = 0;

            if (!isset($scout['id']) || $userId < 1) {
                continue;
            }

            // Task 1117: sichtbar, wenn der User den Scout irgendwann eingestellt hat
            // (Eintrag in scout_expertise_knowledge) ODER ihn aktuell eingestellt hat.
            $result = $this->_db->querySelect(
                'S.expertise, S.hired_by_user_id, K.id AS knowledge_id',
                $prefix . 'scout AS S LEFT JOIN ' . $prefix . 'scout_expertise_knowledge AS K ON K.scout_id = S.id AND K.user_id = ' . (int) $userId,
                'S.id = %d AND (K.id IS NOT NULL OR S.hired_by_user_id = %d)',
                array((int) $scout['id'], (int) $userId),
                1
            );
            $row = $result->fetch_array();
            $result->free();

            if ($row && isset($row['expertise'])) {
                $scouts[$index]['expertise_known'] = 1;
                $scouts[$index]['expertise'] = (int) $row['expertise'];

                // Selbstheilung fuer vor dem Fix eingestellte Scouts: dauerhaft merken.
                if (empty($row['knowledge_id'])) {
                    $this->_db->executeQuery(
                        'INSERT IGNORE INTO ' . $prefix . 'scout_expertise_knowledge (user_id, scout_id, revealed_date) VALUES ('
                        . (int) $userId . ', ' . (int) $scout['id'] . ', ' . (int) $this->_websoccer->getNowAsTimestamp() . ')'
                    );
                }
            }
        }

        return $scouts;
    }

    private static function getPositionOptions() {
        return array(
            '' => 'scouting_camp_any_position',
            'Torwart' => 'option_Torwart',
            'Abwehr' => 'option_Abwehr',
            'Mittelfeld' => 'option_Mittelfeld',
            'Sturm' => 'option_Sturm'
        );
    }
}

?>
