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
 * Settings form for an AI Learning Activities instance.
 *
 * @package    mod_aiactivities
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');
require_once($CFG->dirroot . '/mod/aiactivities/lib.php');

/**
 * Defines the module settings form.
 */
class mod_aiactivities_mod_form extends moodleform_mod {
    /**
     * Defines the form elements.
     *
     * @return void
     */
    public function definition() {
        global $CFG;
        $mform = $this->_form;

        $mform->addElement('header', 'general', get_string('general', 'form'));

        $mform->addElement('text', 'name', get_string('activityname', 'mod_aiactivities'), ['size' => '64']);
        if (!empty($CFG->formatstringstriptags)) {
            $mform->setType('name', PARAM_TEXT);
        } else {
            $mform->setType('name', PARAM_CLEANHTML);
        }
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $this->standard_intro_elements();

        // How the LMS Labs player behaves for learners.
        $mform->addElement('header', 'playerhdr', get_string('player_settings', 'mod_aiactivities'));
        $mform->addElement('select', 'ps_flow', get_string('ps_flow', 'mod_aiactivities'), [
            'must_be_correct' => get_string('ps_flow_must_be_correct', 'mod_aiactivities'),
            'feedback_each' => get_string('ps_flow_feedback_each', 'mod_aiactivities'),
            'review_at_end' => get_string('ps_flow_review_at_end', 'mod_aiactivities'),
        ]);
        $mform->addHelpButton('ps_flow', 'ps_flow', 'mod_aiactivities');
        $mform->addElement('text', 'ps_passMark', get_string('ps_passmark', 'mod_aiactivities'), ['size' => 4]);
        $mform->setType('ps_passMark', PARAM_INT);
        $mform->addHelpButton('ps_passMark', 'ps_passmark', 'mod_aiactivities');
        $mform->addElement('text', 'ps_attempts', get_string('ps_attempts', 'mod_aiactivities'), ['size' => 4]);
        $mform->setType('ps_attempts', PARAM_INT);
        $mform->addElement('text', 'ps_timeLimitMinutes', get_string('ps_timelimit', 'mod_aiactivities'), ['size' => 4]);
        $mform->setType('ps_timeLimitMinutes', PARAM_INT);
        foreach (
            ['shuffleQuestions', 'shuffleAnswers', 'showCorrectAnswers', 'hints', 'certificate', 'lessonMenu',
            'fullscreenButton'] as $key
        ) {
            $mform->addElement('advcheckbox', 'ps_' . $key, get_string('ps_' . strtolower($key), 'mod_aiactivities'));
        }
        $mform->addElement('select', 'ps_sounds', get_string('ps_sounds', 'mod_aiactivities'), [
            'modern' => get_string('ps_sounds_modern', 'mod_aiactivities'),
            'playful' => get_string('ps_sounds_playful', 'mod_aiactivities'),
            'minimal' => get_string('ps_sounds_minimal', 'mod_aiactivities'),
            'off' => get_string('ps_sounds_off', 'mod_aiactivities'),
        ]);
        $mform->addElement('select', 'ps_theme', get_string('ps_theme', 'mod_aiactivities'), [
            'auto' => get_string('ps_theme_auto', 'mod_aiactivities'),
            'light' => get_string('ps_theme_light', 'mod_aiactivities'),
            'dark' => get_string('ps_theme_dark', 'mod_aiactivities'),
        ]);
        if (
            \mod_aiactivities\local\responsible_ai::learner_notice_enabled()
                && \mod_aiactivities\local\responsible_ai::teacher_may_hide_notice()
        ) {
            $mform->addElement('advcheckbox', 'ps_aiNotice', get_string('ps_ainotice', 'mod_aiactivities'));
            $mform->addHelpButton('ps_aiNotice', 'ps_ainotice', 'mod_aiactivities');
            $mform->setDefault('ps_aiNotice', 1);
        }
        foreach (aiactivities_player_setting_defaults() as $key => $default) {
            if ($key !== 'showCredit') {
                $mform->setDefault('ps_' . $key, is_bool($default) ? (int)$default : $default);
            }
        }

        $this->standard_coursemodule_elements();

        $this->add_action_buttons();
    }

    /**
     * Adds the custom completion rules to the form.
     *
     * @return string[] The names of the added elements.
     */
    public function add_completion_rules() {
        $mform = $this->_form;
        $suffix = $this->get_suffix();

        $mform->addElement(
            'checkbox',
            'completionallcorrect' . $suffix,
            get_string('completionallcorrect', 'mod_aiactivities')
        );
        $mform->setDefault('completionallcorrect' . $suffix, 1);
        $mform->addHelpButton('completionallcorrect' . $suffix, 'completionallcorrect', 'mod_aiactivities');

        return ['completionallcorrect' . $suffix];
    }

    /**
     * Reports whether a custom completion rule is enabled.
     *
     * @param array $data The submitted data.
     * @return bool True when the rule is enabled.
     */
    public function completion_rule_enabled($data) {
        $suffix = $this->get_suffix();
        return !empty($data['completionallcorrect' . $suffix]);
    }

    /**
     * Normalises the submitted completion data.
     *
     * @param stdClass $data The submitted data.
     * @return void
     */
    public function data_postprocessing($data) {
        parent::data_postprocessing($data);
        $suffix = $this->get_suffix();
        $data->completionallcorrect = !empty($data->{"completionallcorrect$suffix"}) ? 1 : 0;
        $settings = [];
        foreach (aiactivities_player_setting_defaults() as $key => $default) {
            if (isset($data->{'ps_' . $key})) {
                $settings[$key] = is_bool($default) ? !empty($data->{'ps_' . $key})
                    : (is_int($default) ? (int)$data->{'ps_' . $key} : (string)$data->{'ps_' . $key});
            }
        }
        if (isset($data->ps_aiNotice)) {
            $settings['aiNotice'] = !empty($data->ps_aiNotice);
        }
        if ($settings) {
            $data->playersettings = json_encode($settings);
        }
    }

    /**
     * Prepares the stored data for display in the form.
     *
     * @param array $defaultvalues The current values, modified in place.
     * @return void
     */
    public function data_preprocessing(&$defaultvalues) {
        parent::data_preprocessing($defaultvalues);
        $suffix = $this->get_suffix();
        if (isset($defaultvalues['completionallcorrect'])) {
            $defaultvalues["completionallcorrect$suffix"] = $defaultvalues['completionallcorrect'];
        }
        if (!empty($defaultvalues['instance'])) {
            $settings = aiactivities_player_settings((object)['playersettings' => $defaultvalues['playersettings'] ?? '']);
            foreach ($settings as $key => $value) {
                $defaultvalues['ps_' . $key] = is_bool($value) ? (int)$value : $value;
            }
            $stored = json_decode((string)($defaultvalues['playersettings'] ?? ''), true);
            $shown = !is_array($stored) || !array_key_exists('aiNotice', $stored) || !empty($stored['aiNotice']);
            $defaultvalues['ps_aiNotice'] = $shown ? 1 : 0;
        }
    }

    /**
     * Validates the submitted data.
     *
     * @param array $data The submitted data.
     * @param array $files The submitted files.
     * @return array Validation errors.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (isset($data['ps_passMark']) && ($data['ps_passMark'] < 0 || $data['ps_passMark'] > 100)) {
            $errors['ps_passMark'] = get_string('ps_passmark_error', 'mod_aiactivities');
        }
        foreach (['ps_attempts' => 99, 'ps_timeLimitMinutes' => 600] as $field => $max) {
            if (isset($data[$field]) && ($data[$field] < 0 || $data[$field] > $max)) {
                $errors[$field] = get_string('ps_range_error', 'mod_aiactivities', $max);
            }
        }
        return $errors;
    }
}
