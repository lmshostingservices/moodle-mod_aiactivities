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
 * The LMS Labs player for one set, shown in a frame on the activity page.
 *
 * Learners get their attempt (resumed where they left off); teachers get a preview that saves
 * nothing, or the activity editor. The player is the same one scormquiz.app packages use, built
 * for Moodle (see thirdpartylibs.xml), so it has the whole frame and Moodle's theme never
 * restyles it.
 *
 * @package    mod_aiactivities
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);
$mode = optional_param('mode', 'learner', PARAM_ALPHA);
$index = optional_param('index', -1, PARAM_INT);

$cm = get_coursemodule_from_id('aiactivities', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$instance = $DB->get_record('aiactivities', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/aiactivities:view', $context);

if (!in_array($mode, ['learner', 'preview', 'edit'], true)) {
    $mode = 'learner';
}
if ($mode !== 'learner') {
    require_capability('mod/aiactivities:create', $context);
}

$PAGE->set_url('/mod/aiactivities/play.php', ['id' => $cm->id, 'mode' => $mode]);
$PAGE->set_context($context);
$PAGE->set_pagelayout('embedded');

$questions = aiactivities_get_set($instance);
$released = \mod_aiactivities\local\responsible_ai::is_released($instance);
if (!$questions || ($mode === 'learner' && !$released)) {
    echo $OUTPUT->header();
    $message = get_string($questions ? 'awaiting_review_learner' : 'no_activities_yet', 'mod_aiactivities');
    echo $OUTPUT->notification($message, 'info');
    echo $OUTPUT->footer();
    die();
}

$attemptid = 0;
$saved = '';
if ($mode === 'learner') {
    $attempt = aiactivities_get_attempt($instance, (int)$USER->id, count($questions));
    $attemptid = (int)$attempt->id;
    $saved = aiactivities_player_state((string)$attempt->progressjson);
}

$nexturl = '';
$modinfo = get_fast_modinfo($course);
$cmids = array_keys($modinfo->get_cms());
$pos = array_search($cm->id, $cmids);
if ($pos !== false) {
    for ($i = $pos + 1; $i < count($cmids); $i++) {
        $next = $modinfo->get_cm($cmids[$i]);
        if ($next->uservisible && !$next->is_stealth() && $next->url) {
            $nexturl = $next->url->out(false);
            break;
        }
    }
}

$logo = $OUTPUT->get_compact_logo_url(300, 120) ?: $OUTPUT->get_logo_url(300, 120);
$config = [
    'mode' => $mode,
    'quiz' => aiactivities_player_quiz($instance, $questions, $context),
    'cmid' => (int)$cm->id,
    'sesskey' => sesskey(),
    'ajaxurl' => (new moodle_url('/mod/aiactivities/ajax.php'))->out(false),
    'attemptid' => $attemptid,
    'saved' => $saved,
    'learner' => ['name' => fullname($USER), 'id' => (string)$USER->id],
    'nexturl' => $nexturl,
    'noticehtml' => '',
    'index' => $index,
    'brand' => [
        'logo' => $logo ? $logo->out(false) : null,
        'slogan' => format_string($course->fullname, true, ['context' => context_course::instance($course->id)]),
        'menu' => true,
        // Inside a Moodle page the frame is narrower than a SCORM window: keep the menu a side panel from 900px.
        'wideFrom' => 900,
    ],
];

$player = new moodle_url('/mod/aiactivities/player/player.js', ['v' => get_config('mod_aiactivities', 'version')]);
$css = new moodle_url('/mod/aiactivities/player/player.css', ['v' => get_config('mod_aiactivities', 'version')]);
$fonts = '';
foreach ([400, 500, 600, 700] as $weight) {
    $url = new moodle_url("/mod/aiactivities/fonts/noto-sans-latin-{$weight}-normal.woff2");
    $fonts .= "@font-face{font-family:'Noto Sans';font-style:normal;font-weight:{$weight};font-display:swap;" .
        "src:url('" . $url->out(false) . "') format('woff2');}";
}

// Moodle Design System icons: Moodle's own copy of Font Awesome 6 (solid).
$fa = $PAGE->theme->font_url('fa-solid-900.woff2', 'core');
if ($fa) {
    $fonts .= "@font-face{font-family:'Font Awesome 6 Free';font-style:normal;font-weight:900;font-display:block;" .
        "src:url('" . $fa->out(false) . "') format('woff2');}";
}

// A page of its own rather than a Moodle layout: the player owns the whole frame.
header('Content-Type: text/html; charset=utf-8');
header('X-Frame-Options: SAMEORIGIN');
echo '<!DOCTYPE html>';
echo html_writer::start_tag('html', ['lang' => current_language(), 'dir' => right_to_left() ? 'rtl' : 'ltr']);
echo html_writer::start_tag('head');
echo html_writer::empty_tag('meta', ['charset' => 'utf-8']);
echo html_writer::empty_tag('meta', ['name' => 'viewport', 'content' => 'width=device-width, initial-scale=1']);
echo html_writer::tag('title', format_string($instance->name));
echo html_writer::tag('style', $fonts . 'html,body{margin:0;height:100%}');
echo html_writer::empty_tag('link', ['rel' => 'stylesheet', 'href' => $css->out(false)]);
echo html_writer::end_tag('head');
echo html_writer::start_tag('body');
echo html_writer::div('', '', ['id' => 'sq-root', 'data-lms' => 'moodle']);
echo html_writer::tag(
    'script',
    json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
    ['type' => 'application/json', 'id' => 'aiact-config']
);
echo html_writer::tag('script', '', ['src' => $player->out(false)]);
echo html_writer::end_tag('body');
echo html_writer::end_tag('html');
