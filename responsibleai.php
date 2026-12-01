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
 * Responsible AI overview: how AI-generated sets are checked before learners see them.
 *
 * Gives site administrators the oversight measures the EU AI Act asks deployers to monitor (Articles 14 and 26(5)):
 * which sets wait for a teacher, who released each set and when, how much of it they opened, how long they spent,
 * and how much of the AI's output teachers changed. The same rows download as CSV for the deployer's records
 * (Article 26(6)). The full history of each step is in the Moodle log (events: generated, edited, removed, released).
 *
 * @package    mod_aiactivities
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use mod_aiactivities\local\responsible_ai;

require_login();
admin_externalpage_setup('mod_aiactivities_responsibleai');

$download = optional_param('download', '', PARAM_ALPHA);

$moduleid = $DB->get_field('modules', 'id', ['name' => 'aiactivities'], MUST_EXIST);
$sql = "SELECT a.id, a.name, a.course, c.fullname AS coursename, cm.id AS cmid, a.reviewstatus, a.reviewedby,
               a.timereviewed, a.timegenerated, a.generatedcount, a.editcount, a.removecount, a.previewedcount,
               a.reviewseconds
          FROM {aiactivities} a
          JOIN {course} c ON c.id = a.course
          JOIN {course_modules} cm ON cm.instance = a.id AND cm.module = :moduleid
         WHERE a.timegenerated > 0
      ORDER BY a.timegenerated DESC, a.id DESC";
$records = $DB->get_records_sql($sql, ['moduleid' => $moduleid]);

$reviewerids = array_filter(array_unique(array_map(function ($r) {
    return (int)$r->reviewedby;
}, $records)));
$namefields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
$reviewers = $reviewerids ? $DB->get_records_list('user', 'id', $reviewerids, '', $namefields) : [];

$dateformat = get_string('strftimedatetimeshort', 'langconfig');
$rows = [];
$awaiting = 0;
$released = 0;
$fullyopened = 0;
$changedsum = 0;
$changedsets = 0;
$reviewtimes = [];
foreach ($records as $record) {
    $isreleased = responsible_ai::is_released($record);
    $changed = responsible_ai::changed_percent($record);
    $reviewer = '';
    if ($isreleased && !empty($record->reviewedby) && isset($reviewers[$record->reviewedby])) {
        $reviewer = fullname($reviewers[$record->reviewedby]);
    }
    $generated = (int)$record->generatedcount;
    $current = max(0, $generated - (int)$record->removecount);
    $opened = (int)$record->previewedcount;
    // Review measures exist only for sets generated and released since this was recorded (1.13.0).
    $measured = $isreleased && !empty($record->reviewedby) && $generated > 0;

    if ($isreleased) {
        $released++;
        if ($measured) {
            $reviewtimes[] = (int)$record->reviewseconds;
            if ($current > 0 && $opened >= $current) {
                $fullyopened++;
            }
        }
    } else {
        $awaiting++;
    }
    if ($changed !== null) {
        $changedsum += $changed;
        $changedsets++;
    }

    $rows[] = [
        'course' => format_string($record->coursename, true, ['context' => context_course::instance($record->course)]),
        'name' => format_string($record->name, true, ['context' => context_module::instance($record->cmid)]),
        'url' => (new moodle_url('/mod/aiactivities/view.php', ['id' => $record->cmid]))->out(false),
        'released' => $isreleased,
        'generated' => userdate((int)$record->timegenerated, $dateformat),
        'generatedcount' => $generated > 0 ? $generated : '',
        'editcount' => (int)$record->editcount,
        'removecount' => (int)$record->removecount,
        'changed' => $changed === null ? '' : $changed . '%',
        'opened' => $measured ? get_string(
            'responsibleai_opened',
            'mod_aiactivities',
            (object)['opened' => $opened, 'total' => $current]
        ) : '',
        'reviewtime' => ($measured && $record->reviewseconds > 0) ? format_time((int)$record->reviewseconds) : '',
        'reviewer' => $reviewer,
        'reviewed' => ($isreleased && !empty($record->timereviewed)) ? userdate((int)$record->timereviewed, $dateformat) : '',
    ];
}

if ($download === 'csv') {
    $columns = [
        'course' => get_string('course'),
        'name' => get_string('responsibleai_col_activity', 'mod_aiactivities'),
        'status' => get_string('status'),
        'generated' => get_string('responsibleai_col_generated', 'mod_aiactivities'),
        'generatedcount' => get_string('responsibleai_col_generatedcount', 'mod_aiactivities'),
        'editcount' => get_string('responsibleai_col_edits', 'mod_aiactivities'),
        'removecount' => get_string('responsibleai_col_removed', 'mod_aiactivities'),
        'changed' => get_string('responsibleai_col_changed', 'mod_aiactivities'),
        'opened' => get_string('responsibleai_col_opened', 'mod_aiactivities'),
        'reviewtime' => get_string('responsibleai_col_reviewtime', 'mod_aiactivities'),
        'reviewer' => get_string('responsibleai_col_reviewer', 'mod_aiactivities'),
        'reviewed' => get_string('responsibleai_col_reviewed', 'mod_aiactivities'),
    ];
    $export = array_map(function ($row) {
        $row['status'] = get_string(
            $row['released'] ? 'responsibleai_status_released' : 'responsibleai_status_awaiting',
            'mod_aiactivities'
        );
        unset($row['released'], $row['url']);
        return $row;
    }, $rows);
    \core\dataformat::download_data(
        'aiactivities-responsible-ai-' . date('Ymd'),
        'csv',
        $columns,
        new ArrayIterator($export),
        function ($row) use ($columns) {
            $out = [];
            foreach (array_keys($columns) as $key) {
                $out[] = $row[$key] ?? '';
            }
            return $out;
        }
    );
    die();
}

sort($reviewtimes);
$median = '';
if ($reviewtimes) {
    $middle = intdiv(count($reviewtimes), 2);
    $seconds = $reviewtimes[$middle];
    if (count($reviewtimes) % 2 === 0) {
        $seconds = (int)round(($reviewtimes[$middle - 1] + $reviewtimes[$middle]) / 2);
    }
    $median = format_time($seconds);
}
$reviewedcount = count($reviewtimes);

$context = [
    'paused' => responsible_ai::is_paused(),
    'requirereview' => responsible_ai::requires_review(),
    'settingsurl' => (new moodle_url('/admin/settings.php', ['section' => 'modsettingaiactivities']))->out(false),
    'downloadurl' => (new moodle_url('/mod/aiactivities/responsibleai.php', ['download' => 'csv']))->out(false),
    'hasrows' => !empty($rows),
    'rows' => $rows,
    'stats' => [
        ['label' => get_string('responsibleai_stat_sets', 'mod_aiactivities'), 'value' => count($rows),
            'hint' => get_string('responsibleai_stat_sets_hint', 'mod_aiactivities')],
        ['label' => get_string('responsibleai_stat_awaiting', 'mod_aiactivities'), 'value' => $awaiting,
            'hint' => get_string('responsibleai_stat_awaiting_hint', 'mod_aiactivities')],
        ['label' => get_string('responsibleai_stat_opened', 'mod_aiactivities'),
            'value' => $reviewedcount ? round($fullyopened / $reviewedcount * 100) . '%' : '–',
            'hint' => get_string('responsibleai_stat_opened_hint', 'mod_aiactivities')],
        ['label' => get_string('responsibleai_stat_changed', 'mod_aiactivities'),
            'value' => $changedsets ? round($changedsum / $changedsets) . '%' : '–',
            'hint' => get_string('responsibleai_stat_changed_hint', 'mod_aiactivities')],
        ['label' => get_string('responsibleai_stat_reviewtime', 'mod_aiactivities'), 'value' => $median ?: '–',
            'hint' => get_string('responsibleai_stat_reviewtime_hint', 'mod_aiactivities')],
    ],
];

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('responsibleai_report', 'mod_aiactivities'));
echo $OUTPUT->render_from_template('mod_aiactivities/responsibleai_report', $context);
echo $OUTPUT->footer();
