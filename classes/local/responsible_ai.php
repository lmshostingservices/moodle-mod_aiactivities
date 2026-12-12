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

namespace mod_aiactivities\local;

/**
 * Responsible AI controls (EU AI Act alignment).
 *
 * Three site settings, all under "Responsible AI" on the plugin's settings page:
 * - requirereview: a newly generated set waits for a teacher to check it before learners see it (supports human
 *   oversight and the deployer's use of the content as intended).
 * - learnernotice: learners are told the activities were made with AI and who checked them (Article 50), and the
 *   page carries a machine-readable AI marker.
 * - paused: an administrator can stop all AI generation on the site at once. Existing activities keep working.
 *
 * @package    mod_aiactivities
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class responsible_ai {
    /** @var int The set waits for a teacher to check it. */
    public const STATUS_AWAITING_REVIEW = 0;

    /** @var int The set is released to learners. */
    public const STATUS_RELEASED = 1;

    /** IPTC digital source type for content created by a trained AI model. */
    public const DIGITAL_SOURCE_TYPE = 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia';

    /**
     * Whether a newly generated set must be checked by a teacher before learners see it.
     *
     * @return bool
     */
    public static function requires_review(): bool {
        $value = get_config('mod_aiactivities', 'requirereview');
        return $value === false || $value === null || (string)$value !== '0';
    }

    /**
     * Whether learners are told that the activities were made with AI.
     *
     * @return bool
     */
    public static function learner_notice_enabled(): bool {
        $value = get_config('mod_aiactivities', 'learnernotice');
        return $value === false || $value === null || (string)$value !== '0';
    }

    /**
     * Whether teachers may turn the learner AI notice off for their own activity.
     *
     * @return bool
     */
    public static function teacher_may_hide_notice(): bool {
        $value = get_config('mod_aiactivities', 'learnernotice_teacheroff');
        return $value === false || $value === null || (string)$value !== '0';
    }

    /**
     * Whether learners see the AI notice on this activity: the site's setting, then the teacher's choice
     * (when the site lets teachers choose). The machine-readable marker is added either way.
     *
     * @param \stdClass $instance The aiactivities record.
     * @return bool
     */
    public static function learner_notice_shown(\stdClass $instance): bool {
        if (!self::learner_notice_enabled()) {
            return false;
        }
        if (!self::teacher_may_hide_notice()) {
            return true;
        }
        $settings = json_decode((string)($instance->playersettings ?? ''), true);
        return !is_array($settings) || !array_key_exists('aiNotice', $settings) || !empty($settings['aiNotice']);
    }

    /**
     * Whether an administrator has paused AI generation on this site.
     *
     * @return bool
     */
    public static function is_paused(): bool {
        return (string)get_config('mod_aiactivities', 'aipaused') === '1';
    }

    /**
     * Whether learners may see the instance's current set.
     *
     * @param \stdClass $instance The aiactivities record.
     * @return bool
     */
    public static function is_released(\stdClass $instance): bool {
        // Records without the field (rows read before the upgrade ran) were live already.
        return !isset($instance->reviewstatus) || (int)$instance->reviewstatus === self::STATUS_RELEASED;
    }

    /**
     * The review fields to write alongside a newly generated set.
     *
     * @param int|null $now Time of generation, for tests.
     * @param int $generated Activities the AI produced.
     * @return array Field => value.
     */
    public static function fields_for_new_set(?int $now = null, int $generated = 0): array {
        return [
            'reviewstatus' => self::requires_review() ? self::STATUS_AWAITING_REVIEW : self::STATUS_RELEASED,
            'reviewedby' => 0,
            'timereviewed' => 0,
            'timegenerated' => $now ?? time(),
            'generatedcount' => $generated,
            'editcount' => 0,
            'removecount' => 0,
            'previewedcount' => 0,
            'reviewseconds' => 0,
        ];
    }

    /**
     * Applies the review fields for a newly generated set to an update record.
     *
     * @param \stdClass $update The record about to be written to the aiactivities table.
     * @param int $generated Activities the AI produced.
     * @return \stdClass The same record.
     */
    public static function apply_new_set(\stdClass $update, int $generated = 0): \stdClass {
        foreach (self::fields_for_new_set(null, $generated) as $field => $value) {
            $update->$field = $value;
        }
        return $update;
    }

    /**
     * Releases the instance's current set to learners, recording who checked it.
     *
     * @param \stdClass $instance The aiactivities record.
     * @param \stdClass $cm The course module.
     * @param \context_module $context The module context.
     * @param int $userid The teacher releasing it.
     * @param int $reviewseconds Seconds the teacher spent on the review, as measured in the browser.
     * @param int $previewed Activities the teacher opened (previewed or edited) before releasing.
     * @return \stdClass The updated record.
     */
    public static function release(
        \stdClass $instance,
        \stdClass $cm,
        \context_module $context,
        int $userid,
        int $reviewseconds = 0,
        int $previewed = 0
    ): \stdClass {
        global $DB;

        $count = self::count_activities($instance);
        $update = (object)[
            'id' => $instance->id,
            'reviewstatus' => self::STATUS_RELEASED,
            'reviewedby' => $userid,
            'timereviewed' => time(),
            'previewedcount' => max(0, min($previewed, $count)),
            'reviewseconds' => max(0, min($reviewseconds, DAYSECS)),
        ];
        $DB->update_record('aiactivities', $update);

        $event = \mod_aiactivities\event\activities_released::create([
            'objectid' => $instance->id,
            'context' => $context,
            'other' => [
                'activitycount' => $count,
                'previewedcount' => $update->previewedcount,
                'reviewseconds' => $update->reviewseconds,
                'generatedcount' => (int)($instance->generatedcount ?? 0),
                'editcount' => (int)($instance->editcount ?? 0),
                'removecount' => (int)($instance->removecount ?? 0),
            ],
        ]);
        $event->add_record_snapshot('course_modules', $cm);
        $event->trigger();

        foreach ((array)$update as $field => $value) {
            $instance->$field = $value;
        }
        return $instance;
    }

    /**
     * Records that a set was generated with AI, in the Moodle log.
     *
     * @param \stdClass $instance The aiactivities record.
     * @param \context_module $context The module context.
     * @param int $activitycount Activities in the new set.
     * @param string $engine 'lmslabs' or 'ownai' (Bring your own AI).
     * @param string $language Generation language code.
     * @param bool $narrated Whether narration was generated.
     * @param string $requestid The generation job or request ID, if the service gave one.
     * @return void
     */
    public static function log_generated(
        \stdClass $instance,
        \context_module $context,
        int $activitycount,
        string $engine,
        string $language,
        bool $narrated,
        string $requestid = ''
    ): void {
        $source = self::ai_source($engine);
        $event = \mod_aiactivities\event\activities_generated::create([
            'objectid' => $instance->id,
            'context' => $context,
            'other' => [
                'activitycount' => $activitycount,
                'engine' => $engine,
                'provider' => $source['provider'],
                'model' => $source['model'],
                'requestid' => $requestid,
                'language' => $language,
                'narrated' => $narrated ? 1 : 0,
                'requiresreview' => self::requires_review() ? 1 : 0,
            ],
        ]);
        $event->trigger();
    }

    /**
     * Which AI wrote a set: the provider, and the model where the site chose it.
     *
     * Sets written by LMS Labs credits name the service; the service chooses its model. Sets written on the site's
     * own AI (Bring your own AI, in LMS Labs Central Config) name the vendor and model from that configuration,
     * or Moodle's AI subsystem, whose provider the site administrator configures in Moodle.
     *
     * @param string $engine 'lmslabs' or 'ownai'.
     * @return array provider and model (model may be empty).
     */
    public static function ai_source(string $engine): array {
        if ($engine !== 'ownai' || !class_exists('\\local_aiconfig\\byok\\router')) {
            return ['provider' => 'lmslabs', 'model' => ''];
        }
        $router = '\\local_aiconfig\\byok\\router';
        $source = $router::source('mod_aiactivities', $router::TEXT);
        if ($source === $router::MOODLE) {
            return ['provider' => 'moodle', 'model' => ''];
        }
        $vendor = (string)$router::vendor($router::TEXT);
        $model = ($vendor !== '' && class_exists('\\local_aiconfig\\byok\\ai'))
            ? \local_aiconfig\byok\ai::model($vendor, 'text') : '';
        return ['provider' => $vendor !== '' ? $vendor : 'ownai', 'model' => $model];
    }

    /**
     * Counts a teacher's change to the current set: an edit, a removal, or an undone removal.
     *
     * @param int $instanceid The aiactivities id.
     * @param string $field editcount or removecount.
     * @param int $delta +1, or -1 when a removal is undone.
     * @return void
     */
    public static function count_change(int $instanceid, string $field, int $delta = 1): void {
        global $DB;
        if (!in_array($field, ['editcount', 'removecount'], true)) {
            throw new \coding_exception('Unknown counter: ' . $field);
        }
        $current = (int)$DB->get_field('aiactivities', $field, ['id' => $instanceid]);
        $DB->set_field('aiactivities', $field, max(0, $current + $delta), ['id' => $instanceid]);
    }

    /**
     * Share of the AI's activities a teacher changed (edited or removed), as a whole percentage.
     *
     * Near 0% across many sets can mean sets are released without real checking (automation bias).
     *
     * @param \stdClass $instance The aiactivities record.
     * @return int|null Percentage, or null when nothing was generated.
     */
    public static function changed_percent(\stdClass $instance): ?int {
        $generated = (int)($instance->generatedcount ?? 0);
        if ($generated <= 0) {
            return null;
        }
        $changed = (int)($instance->editcount ?? 0) + (int)($instance->removecount ?? 0);
        return (int)round(min(1, $changed / $generated) * 100);
    }

    /**
     * Counts the activities in the instance's stored set.
     *
     * @param \stdClass $instance The aiactivities record.
     * @return int
     */
    public static function count_activities(\stdClass $instance): int {
        if (empty($instance->activitiesjson)) {
            return 0;
        }
        $decoded = json_decode((string)\mod_aiactivities\manifest_storage::decompress($instance->activitiesjson), true);
        return is_array($decoded) ? count($decoded) : 0;
    }

    /**
     * Whether any activity in a set carries narration.
     *
     * @param array|null $activities The decoded set.
     * @return bool
     */
    public static function has_narration(?array $activities): bool {
        foreach ((array)$activities as $activity) {
            // Narration is stored as base64 audio on each activity (see player.js).
            if (is_array($activity) && !empty($activity['audioData'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * The line shown to teachers once a set is released.
     *
     * @param \stdClass $instance The aiactivities record.
     * @return string
     */
    public static function teacher_status_message(\stdClass $instance): string {
        if (!empty($instance->reviewedby)) {
            $user = \core_user::get_user((int)$instance->reviewedby);
            if ($user && empty($user->deleted)) {
                return get_string('review_released_by', 'mod_aiactivities', (object)[
                    'name' => fullname($user),
                    'date' => userdate((int)$instance->timereviewed, get_string('strftimedatetimeshort', 'langconfig')),
                ]);
            }
        }
        return get_string('review_released', 'mod_aiactivities');
    }

    /**
     * HTML for the settings page: the learner notice as learners see it, with sample values.
     *
     * Built as one line of HTML because admin setting descriptions pass through Markdown.
     *
     * @return string HTML.
     */
    public static function notice_preview_html(): string {
        global $USER;
        $name = get_string('learnernotice_preview_teacher', 'mod_aiactivities');
        if (isloggedin() && !isguestuser()) {
            $name = fullname($USER);
        }
        $message = get_string('ainotice_reviewed', 'mod_aiactivities', (object)[
            'name' => $name,
            'date' => userdate(time(), get_string('strftimedate', 'langconfig')),
        ]);
        $notice = \html_writer::span(
            \html_writer::tag('i', '', ['class' => 'fa-solid fa-wand-magic-sparkles']),
            'ala-ai-notice-icon',
            ['aria-hidden' => 'true']
        ) .
            \html_writer::span(
                \html_writer::span(
                    get_string('ainotice_badge', 'mod_aiactivities'),
                    'mds-badge badge mds-badge--subtle mds-badge--info ala-ai-notice-badge'
                ) . ' ' .
                \html_writer::span(s($message)) . ' ' .
                \html_writer::span(get_string('ainotice_voice', 'mod_aiactivities'), 'ala-ai-notice-voice'),
                'ala-ai-notice-text'
            ) .
            \html_writer::span(get_string('ainotice_about', 'mod_aiactivities'), 'ala-ai-notice-link');
        $state = self::learner_notice_enabled() ? 'learnernotice_preview_on' : 'learnernotice_preview_off';
        $html = \html_writer::div(
            \html_writer::div($notice, 'ala-ai-notice') .
            \html_writer::div(get_string($state, 'mod_aiactivities'), 'ala-help ala-settings-preview-note'),
            'ala-container mds-premium ala-settings-preview'
        );
        return str_replace(["\r", "\n"], ' ', $html);
    }

    /**
     * Template context for the AI notice and marker shown with the activities.
     *
     * @param \stdClass $instance The aiactivities record.
     * @param bool $narrated Whether the set carries AI narration.
     * @return array
     */
    public static function notice_context(\stdClass $instance, bool $narrated): array {
        $reviewer = '';
        if (!empty($instance->reviewedby)) {
            $user = \core_user::get_user((int)$instance->reviewedby);
            if ($user && empty($user->deleted)) {
                $reviewer = fullname($user);
            }
        }

        if ($reviewer !== '') {
            $message = get_string('ainotice_reviewed', 'mod_aiactivities', (object)[
                'name' => $reviewer,
                'date' => userdate((int)$instance->timereviewed, get_string('strftimedate', 'langconfig')),
            ]);
        } else {
            $message = get_string('ainotice_generic', 'mod_aiactivities');
        }

        $marker = [
            '@context' => 'https://schema.org',
            '@type' => 'LearningResource',
            'name' => format_string($instance->name),
            'creativeWorkStatus' => self::is_released($instance) ? 'Published' : 'Draft',
            'digitalSourceType' => self::DIGITAL_SOURCE_TYPE,
            'creator' => ['@type' => 'SoftwareApplication', 'name' => 'AI Learning Activities (LMS Labs)'],
        ];
        if (!empty($instance->timegenerated)) {
            $marker['dateCreated'] = date('c', (int)$instance->timegenerated);
        }
        if ($reviewer !== '') {
            $marker['contributor'] = ['@type' => 'Role', 'roleName' => 'Reviewer', 'name' => $reviewer];
        }

        return [
            'show' => self::learner_notice_shown($instance),
            'message' => $message,
            'narrated' => $narrated,
            'reviewed' => $reviewer !== '',
            'marker' => json_encode($marker, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ];
    }
}
