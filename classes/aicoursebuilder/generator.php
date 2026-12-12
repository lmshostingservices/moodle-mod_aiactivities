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

namespace mod_aiactivities\aicoursebuilder;

/**
 * AI Course Builder adapter for AI Learning Activities.
 *
 * @package    mod_aiactivities
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generator {
    /** @var string Component name registered with AI Course Builder. */
    private const COMPONENT = 'mod_aiactivities';

    /** @var int Activities generated when the lesson length is unknown. */
    private const ACTIVITY_COUNT = 5;

    /**
     * Credits a lesson's set will cost on LMS Labs (2 per activity).
     *
     * @param array $brief The lesson brief from AI Course Builder.
     * @return int
     */
    public static function native_estimate(array $brief): int {
        // Two credits an activity, three when it is read aloud (as on the activity's own form).
        return self::activity_count($brief) * (self::voiceover($brief) ? 3 : 2);
    }

    /**
     * Whether the teacher chose pictures and voiceover in AI Course Builder (on unless switched off).
     *
     * @param array $brief The lesson brief from AI Course Builder.
     * @return bool
     */
    public static function voiceover(array $brief): bool {
        $program = is_array($brief['program'] ?? null) ? $brief['program'] : [];
        return !array_key_exists('media', $program) || !empty($program['media']);
    }

    /**
     * How many activities fit the lesson: about one for every 12 minutes of the session,
     * between 3 and 8. Five when the session length is unknown.
     *
     * @param array $brief
     * @return int
     */
    public static function activity_count(array $brief): int {
        $minutes = (int)(($brief['lesson'] ?? [])['minutes'] ?? 0);
        if ($minutes <= 0) {
            return self::ACTIVITY_COUNT;
        }
        return max(3, min(8, (int)round($minutes / 12)));
    }

    /**
     * Starts generating a set for one lesson and returns the job id to poll.
     *
     * @param int $cmid The course module id of the Learning Activities instance.
     * @param array $brief The lesson brief from AI Course Builder.
     * @return string The job id.
     */
    public static function native_generate(int $cmid, array $brief): string {
        global $DB;
        self::load_native_helpers();
        if (\mod_aiactivities\local\responsible_ai::is_paused()) {
            throw new \moodle_exception('error_ai_paused', 'mod_aiactivities');
        }
        [$siteid, $apikey] = \aiactivities_get_credentials();
        $ownai = \mod_aiactivities\byok::uses('text');
        if (!$ownai && ($siteid === '' || $apikey === '')) {
            throw new \moodle_exception('not_configured', 'mod_aiactivities');
        }
        $lesson = is_array($brief['lesson'] ?? null) ? $brief['lesson'] : [];
        $content = trim((string)($lesson['content'] ?? ''));
        if (strlen($content) < 50) {
            throw new \moodle_exception('error_no_content', 'mod_aiactivities');
        }
        $program = is_array($brief['program'] ?? null) ? $brief['program'] : [];
        $payload = [
            'siteId' => $siteid,
            'apiKey' => $apikey,
            'content' => substr($content, 0, 50000),
            'language' => clean_param((string)($program['language'] ?? 'en-AU'), PARAM_TEXT),
            'activityCount' => self::activity_count($brief),
            'route' => ($program['framework'] ?? 'vet') === 'vet' ? 'vet' : 'general',
            'voiceoverEnabled' => self::voiceover($brief),
        ];
        // Session length, for the service's activity-duration guidance. Only sent when known: the service
        // refuses a length below one minute, which failed every lesson without one.
        $minutes = (int)(($brief['lesson'] ?? [])['minutes'] ?? 0);
        if ($minutes > 0) {
            $payload['sessionMinutes'] = min(1440, $minutes);
        }
        if (self::voiceover($brief)) {
            // The activity form's default voice.
            $payload['voiceGender'] = 'female';
            $payload['voiceId'] = 'Zephyr';
        }
        // From 2.0 the set is written by the LMS Labs quiz engine, in the player's format, with every type.
        $payload['format'] = 'quiz';
        $payload['engine'] = \aiactivities_engine_request((string)$payload['content'], [
            'language' => $payload['language'],
            'activitycount' => $payload['activityCount'],
            'activitytypes' => \mod_aiactivities\local\activity_types::all(),
            'scenariomode' => false,
            'scenario' => [],
        ]);
        // Remember the voice, so the saved set plays it like a set made on the activity's form.
        $cm = get_coursemodule_from_id('aiactivities', $cmid, 0, false, MUST_EXIST);
        $voice = (object)['id' => (int)$cm->instance, 'voiceoverenabled' => self::voiceover($brief) ? 1 : 0];
        if (self::voiceover($brief)) {
            $voice->voicegender = 'female';
            $voice->voiceid = 'Zephyr';
        }
        $DB->update_record('aiactivities', $voice);
        if ($ownai) {
            // Written on the site's own AI (Bring your own AI) by a background task.
            $started = \mod_aiactivities\byok::start($payload, \context_module::instance($cm->id));
            return clean_param((string)$started['jobId'], PARAM_ALPHANUMEXT);
        }
        $curl = new \curl();
        $curl->setopt([
            'CURLOPT_TIMEOUT' => 30,
            'CURLOPT_CONNECTTIMEOUT' => 10,
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            'CURLOPT_FOLLOWLOCATION' => false,
        ]);
        $curl->setHeader(['Content-Type: application/json']);
        $response = $curl->post(
            \aiactivities_get_api_base() . '/api/generate-aiactivities/start',
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );
        $decoded = json_decode((string)$response, true);
        if (
            $curl->get_errno() || (int)($curl->get_info()['http_code'] ?? 0) !== 200
                || empty($decoded['ok']) || empty($decoded['jobId'])
        ) {
            throw new \moodle_exception(
                'generationfailed',
                'local_aicoursebuilder',
                '',
                'Learning Activities could not start generation.'
            );
        }
        return clean_param((string)$decoded['jobId'], PARAM_ALPHANUMEXT);
    }

    /**
     * Polls a generation job and stores the set once it is done.
     *
     * @param int $cmid The course module id of the Learning Activities instance.
     * @param string $jobid The job id from native_generate().
     * @return array status, retryable and, when relevant, error or result.
     */
    public static function native_status(int $cmid, string $jobid): array {
        self::load_native_helpers();
        global $DB;
        $curl = new \curl();
        $curl->setopt([
            'CURLOPT_TIMEOUT' => 20,
            'CURLOPT_CONNECTTIMEOUT' => 10,
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            'CURLOPT_FOLLOWLOCATION' => false,
        ]);
        if (\mod_aiactivities\byok::is_job($jobid)) {
            $cm = get_coursemodule_from_id('aiactivities', $cmid, 0, false, MUST_EXIST);
            $payload = \mod_aiactivities\byok::poll($jobid, \context_module::instance($cm->id));
            if (empty($payload['ok'])) {
                return ['status' => 'failed', 'retryable' => false,
                    'error' => clean_param((string)($payload['error'] ?? 'Generation failed.'), PARAM_TEXT)];
            }
            if (($payload['status'] ?? '') === 'done' && empty($payload['result']['ok'])) {
                return ['status' => 'failed', 'retryable' => false,
                    'error' => clean_param((string)($payload['result']['error'] ?? 'Generation failed.'), PARAM_TEXT)];
            }
            $unavailable = false;
        } else {
            $url = \aiactivities_get_api_base() . '/api/jobs/' . rawurlencode($jobid);
            $payload = json_decode((string)$curl->get($url), true);
            $unavailable = $curl->get_errno() || (int)($curl->get_info()['http_code'] ?? 0) !== 200 || !is_array($payload);
        }
        if ($unavailable) {
            return ['status' => 'blocked', 'retryable' => false, 'error' => 'Learning Activities job status is unavailable.'];
        }
        if (($payload['status'] ?? '') === 'error') {
            $error = clean_param((string)($payload['error'] ?? 'Generation failed.'), PARAM_TEXT);
            return ['status' => 'failed', 'retryable' => false, 'error' => $error];
        }
        if (($payload['status'] ?? '') !== 'done') {
            return ['status' => 'running', 'retryable' => false];
        }
        $activities = \mod_aiactivities\local\quiz_format::normalise($payload['result']['activities'] ?? null);
        if (!$activities) {
            return ['status' => 'failed', 'retryable' => false, 'error' => 'Learning Activities completed without activity data.'];
        }
        $cm = get_coursemodule_from_id('aiactivities', $cmid, 0, false, MUST_EXIST);
        $instance = $DB->get_record('aiactivities', ['id' => $cm->instance], '*', MUST_EXIST);
        $options = [
            'language' => clean_param((string)($instance->language ?: 'en-AU'), PARAM_TEXT),
            'activitycount' => count($activities),
        ];
        // Stored the same way the teacher flow stores a generated set (ajax.php
        // aiactivities_store_activities); the builder always asks for every type.
        $update = new \stdClass();
        $update->id = (int)$instance->id;
        $update->activitiesjson = \mod_aiactivities\manifest_storage::compress(json_encode($activities));
        $update->language = $options['language'];
        $update->activitycount = $options['activitycount'];
        $update->voiceoverenabled = (int)!empty($instance->voiceoverenabled);
        $update->activitytypes = \mod_aiactivities\local\activity_types::ALL;
        $update->timemodified = time();
        // Same responsible AI rule as the teacher flow: a new set waits for a teacher when the site asks for that.
        \mod_aiactivities\local\responsible_ai::apply_new_set($update, count($activities));
        $DB->update_record('aiactivities', $update);
        $instance = $DB->get_record('aiactivities', ['id' => $instance->id], '*', MUST_EXIST);
        \mod_aiactivities\local\responsible_ai::log_generated(
            $instance,
            \context_module::instance($cm->id),
            count($activities),
            \mod_aiactivities\byok::uses('text') ? 'ownai' : 'lmslabs',
            $options['language'],
            false
        );
        return ['status' => 'complete', 'retryable' => false, 'result' => ['activitycount' => count($activities)]];
    }

    /**
     * Confirms the stored set matches what the job reported.
     *
     * @param int $cmid The course module id of the Learning Activities instance.
     * @param array $result The result returned by native_status().
     * @return void
     */
    public static function native_save_result(int $cmid, array $result): void {
        global $DB;
        $cm = get_coursemodule_from_id('aiactivities', $cmid, 0, false, MUST_EXIST);
        $instance = $DB->get_record('aiactivities', ['id' => $cm->instance], '*', MUST_EXIST);
        $activities = json_decode(\mod_aiactivities\manifest_storage::decompress($instance->activitiesjson) ?? '', true);
        if (!is_array($activities) || count($activities) !== (int)($result['activitycount'] ?? 0)) {
            throw new \moodle_exception('emptygeneratorresult', 'local_aicoursebuilder');
        }
    }

    /**
     * Loads the libraries the native calls need.
     *
     * @return void
     */
    private static function load_native_helpers(): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        require_once($CFG->dirroot . '/mod/aiactivities/lib.php');
    }

    /**
     * Whether AI Course Builder is installed and knows this component.
     *
     * @return bool
     */
    public static function is_available(): bool {
        return class_exists('\local_aicoursebuilder\local\generator_runtime')
            && \local_aicoursebuilder\local\generator_runtime::component_available(self::COMPONENT);
    }

    /**
     * Cost estimate through AI Course Builder's runtime.
     *
     * @param array $brief The lesson brief.
     * @return int
     */
    public static function estimate(array $brief): int {
        return \local_aicoursebuilder\local\generator_runtime::estimate(self::COMPONENT, $brief);
    }

    /**
     * Starts generation through AI Course Builder's runtime.
     *
     * @param int $cmid The course module id.
     * @param array $brief The lesson brief.
     * @return string The job id.
     */
    public static function generate(int $cmid, array $brief): string {
        return \local_aicoursebuilder\local\generator_runtime::generate(self::COMPONENT, $cmid, $brief);
    }

    /**
     * Polls generation through AI Course Builder's runtime.
     *
     * @param int $cmid The course module id.
     * @param string $jobid The job id.
     * @return array
     */
    public static function status(int $cmid, string $jobid): array {
        return \local_aicoursebuilder\local\generator_runtime::status(self::COMPONENT, $cmid, $jobid);
    }
}
