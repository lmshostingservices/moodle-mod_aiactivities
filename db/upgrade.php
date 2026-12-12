<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Upgrade steps for mod_aiactivities.
 *
 * @package    mod_aiactivities
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs the upgrade steps for this plugin.
 *
 * @param int $oldversion The version currently installed on the site.
 * @return bool True on success.
 */
function xmldb_aiactivities_upgrade($oldversion) {
    global $CFG, $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026072300) {
        upgrade_mod_savepoint(true, 2026072300, 'aiactivities');
    }

    if ($oldversion < 2026082800) {
        // The narration columns were introduced in release 1.6.0 without a
        // matching upgrade step, so sites upgrading from an earlier release
        // may still be missing them.
        $table = new xmldb_table('aiactivities');

        $field = new xmldb_field(
            'voiceoverenabled',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'completionallcorrect'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field(
            'voicegender',
            XMLDB_TYPE_CHAR,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            'female',
            'voiceoverenabled'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field(
            'voiceid',
            XMLDB_TYPE_CHAR,
            '50',
            null,
            XMLDB_NOTNULL,
            null,
            'Zephyr',
            'voicegender'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        } else {
            // Release 1.6.5 changed the default voice, but the column default
            // was left at the previous value.
            $dbman->change_field_default($table, $field);
        }

        upgrade_mod_savepoint(true, 2026082800, 'aiactivities');
    }

    if ($oldversion < 2026102300) {
        // Release 1.10.0 lets a teacher restrict a set to chosen activity types.
        // Every existing set was generated from all of them.
        $table = new xmldb_table('aiactivities');
        $field = new xmldb_field(
            'activitytypes',
            XMLDB_TYPE_CHAR,
            '255',
            null,
            XMLDB_NOTNULL,
            null,
            \mod_aiactivities\local\activity_types::ALL,
            'voiceid'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026102300, 'aiactivities');
    }

    if ($oldversion < 2026112800) {
        // Release 1.13.0 (responsible AI, EU AI Act): a generated set can wait for a teacher to check it
        // before learners see it. Every existing set is already live, so it stays released.
        $table = new xmldb_table('aiactivities');
        $fields = [
            new xmldb_field('reviewstatus', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1', 'activitytypes'),
            new xmldb_field('reviewedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'reviewstatus'),
            new xmldb_field('timereviewed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'reviewedby'),
            new xmldb_field('timegenerated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timereviewed'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_mod_savepoint(true, 2026112800, 'aiactivities');
    }

    if ($oldversion < 2026113000) {
        // Release 1.13.0: oversight measures for the current set (EU AI Act, Articles 14 and 26(5)).
        $table = new xmldb_table('aiactivities');
        $fields = [
            new xmldb_field('generatedcount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timegenerated'),
            new xmldb_field('editcount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'generatedcount'),
            new xmldb_field('removecount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'editcount'),
            new xmldb_field('previewedcount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'removecount'),
            new xmldb_field('reviewseconds', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'previewedcount'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_mod_savepoint(true, 2026113000, 'aiactivities');
    }

    if ($oldversion < 2026121200) {
        // Release 2.0.0: the LMS Labs player. A teacher's player settings (flow, hints, sounds and so on).
        $table = new xmldb_table('aiactivities');
        $field = new xmldb_field('playersettings', XMLDB_TYPE_TEXT, null, null, null, null, null, 'reviewseconds');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026121200, 'aiactivities');
    }

    if ($oldversion < 2026121201) {
        // Release 2.0.0: every set moves to the player's format (eight types become their closest player type;
        // Flashcards stay Flashcards), and a stored type choice keeps its meaning. Learners part way through a
        // set start it again in the new player; anyone who had finished it stays complete.
        require_once($CFG->dirroot . '/mod/aiactivities/lib.php');
        $instances = $DB->get_recordset('aiactivities', null, 'id', 'id, activitiesjson, activitytypes');
        foreach ($instances as $instance) {
            $update = (object)['id' => $instance->id];
            if (!empty($instance->activitiesjson)) {
                $decoded = json_decode((string)\mod_aiactivities\manifest_storage::decompress($instance->activitiesjson), true);
                if (is_array($decoded)) {
                    $update->activitiesjson = \mod_aiactivities\manifest_storage::compress(
                        json_encode(\mod_aiactivities\local\quiz_format::normalise($decoded))
                    );
                }
            }
            $types = \mod_aiactivities\local\activity_types::parse((string)$instance->activitytypes);
            $update->activitytypes = \mod_aiactivities\local\activity_types::to_stored_value($types);
            $DB->update_record('aiactivities', $update);
        }
        $instances->close();
        $DB->set_field('aiactivities_attempts', 'progressjson', '', ['status' => 0]);
        $DB->set_field('aiactivities_attempts', 'currentactivity', 0, ['status' => 0]);
        $DB->set_field('aiactivities_attempts', 'completedcount', 0, ['status' => 0]);
        upgrade_mod_savepoint(true, 2026121201, 'aiactivities');
    }

    return true;
}
