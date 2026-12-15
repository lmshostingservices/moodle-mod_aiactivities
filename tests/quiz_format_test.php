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

namespace mod_aiactivities;

use mod_aiactivities\local\quiz_format;

/**
 * Tests for the 2.0 activity format: conversion from 1.x, teacher edits, and the player's saved state.
 *
 * @package    mod_aiactivities
 * @category   test
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_aiactivities\local\quiz_format
 */
final class quiz_format_test extends \advanced_testcase {
    /**
     * A set with one activity of each 1.x type.
     *
     * @return array
     */
    protected function legacy_set(): array {
        return [
            ['type' => 'cardselect', 'title' => 'Controls', 'question' => 'Which control is most effective?',
                'cards' => [
                    ['label' => 'Elimination', 'description' => 'Remove the hazard'],
                    ['label' => 'PPE', 'description' => 'Wear gear'],
                ],
                'correctIndex' => 0, 'explanations' => ['Correct. Removing it is best.', 'Incorrect.'], 'audioData' => 'T2dnUw=='],
            ['type' => 'columnsort', 'title' => 'Safe or not', 'question' => 'Sort these',
                'columnA' => 'Safe', 'columnB' => 'Unsafe',
                'items' => [['text' => 'Guard on', 'column' => 'A'], ['text' => 'Guard off', 'column' => 'B']]],
            ['type' => 'categorysort', 'title' => 'Groups', 'question' => "Sam starts on site.\n\nSort the controls",
                'categories' => ['Engineering', 'Admin'],
                'items' => [['text' => 'Guard', 'category' => 'Engineering'], ['text' => 'Roster', 'category' => 'Admin']]],
            ['type' => 'matching', 'title' => 'Terms', 'question' => 'Match', 'pairs' => [['left' => 'PPE', 'right' => 'Gear'],
                ['left' => 'JSA', 'right' => 'Analysis']]],
            ['type' => 'ordering', 'title' => 'Steps', 'question' => 'Order', 'items' => ['Stop', 'Report', 'Record']],
            ['type' => 'flashcards', 'title' => 'Cards', 'question' => 'Revise', 'cards' => [['front' => 'PPE?', 'back' => 'Gear'],
                ['front' => 'JSA?', 'back' => 'Job safety analysis']]],
            ['type' => 'truefalseswipe', 'title' => 'Facts', 'question' => 'True or false?', 'statements' => [
                ['text' => 'PPE is last', 'correct' => true, 'explanation' => 'It relies on people.'],
                ['text' => 'Elimination is last', 'correct' => false, 'explanation' => 'It is first.']]],
            ['type' => 'fillinblank', 'title' => 'Fill', 'question' => 'Complete', 'text' => 'Wear ___1___ and follow the ___2___.',
                'blanks' => [['answer' => 'hierarchy', 'position' => 1], ['answer' => 'PPE', 'position' => 0]],
                'distractors' => ['rules']],
        ];
    }

    /**
     * Every 1.x type converts to its closest player type, keeping its content and narration.
     */
    public function test_converts_every_legacy_type(): void {
        $this->resetAfterTest();
        $set = quiz_format::normalise($this->legacy_set());
        $this->assertSame(
            ['single', 'swipe', 'category_sort', 'matching', 'ordering', 'flashcards', 'swipe', 'drag_words'],
            array_column($set, 'type')
        );
        $this->assertSame(['q1', 'q2', 'q3', 'q4', 'q5', 'q6', 'q7', 'q8'], array_column($set, 'id'));
        foreach ($set as $q) {
            $this->assertNull(quiz_format::problem($q), $q['type']);
        }
        $this->assertTrue($set[0]['options'][0]['correct']);
        $this->assertSame('Correct. Removing it is best.', $set[0]['feedbackCorrect']);
        $this->assertSame('T2dnUw==', $set[0]['audioData']);
        $this->assertSame('scenario', $set[2]['style']);
        $this->assertSame('right', $set[6]['cards'][0]['side']);
        $this->assertSame('Wear [[1]] and follow the [[2]].', $set[7]['passage']);
        $this->assertSame(['PPE', 'hierarchy'], array_column($set[7]['gaps'], 'answer'));
        // Already converted: unchanged.
        $this->assertSame($set, quiz_format::normalise($set));
    }

    /**
     * A teacher's edit changes wording and answers, never the type, the id or the drawing.
     */
    public function test_apply_edit_keeps_what_is_not_editable(): void {
        $this->resetAfterTest();
        $stored = ['id' => 'q4', 'type' => 'hotspot', 'prompt' => 'Where is the valve?', 'hint' => '', 'feedbackCorrect' => 'Yes',
            'feedbackIncorrect' => 'No', 'diagram' => ['svg' => '<svg viewBox="0 0 400 300"></svg>',
            'targets' => [
                ['id' => 't1', 'label' => 'Valve', 'x' => 10, 'y' => 20],
                ['id' => 't2', 'label' => 'Pump', 'x' => 50, 'y' => 50],
            ]],
            'correctTargetId' => 't1', 'audioData' => 'abc'];
        $edited = $stored;
        $edited['type'] = 'single';
        $edited['prompt'] = 'Where is the <b>main</b> valve?';
        $edited['diagram']['svg'] = '<svg onload="alert(1)"></svg>';
        $edited['diagram']['targets'][0]['label'] = 'Main valve';
        $edited['diagram']['targets'][0]['x'] = 99;
        unset($edited['audioData']);
        $q = quiz_format::apply_edit($stored, $edited);
        $this->assertSame('hotspot', $q['type']);
        $this->assertSame('Where is the main valve?', $q['prompt']);
        $this->assertSame($stored['diagram']['svg'], $q['diagram']['svg']);
        $this->assertSame('Main valve', $q['diagram']['targets'][0]['label']);
        $this->assertSame(10, $q['diagram']['targets'][0]['x']);
        $this->assertSame('abc', $q['audioData']);
    }

    /**
     * An edit that cannot be marked reliably is refused.
     */
    public function test_apply_edit_refuses_unmarkable(): void {
        $this->resetAfterTest();
        $stored = quiz_format::normalise($this->legacy_set())[0];
        $edited = $stored;
        $edited['options'][1]['correct'] = true;
        $this->expectException(\moodle_exception::class);
        quiz_format::apply_edit($stored, $edited);
    }

    /**
     * The player's state is saved on the attempt; finishing completes it and keeps the best score.
     */
    public function test_save_player_state(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/aiactivities/lib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $instance = $this->getDataGenerator()->create_module('aiactivities', ['course' => $course->id]);
        $record = $DB->get_record('aiactivities', ['id' => $instance->id]);
        aiactivities_store_set($record->id, quiz_format::normalise($this->legacy_set()));
        $record = $DB->get_record('aiactivities', ['id' => $instance->id]);
        $this->setUser($user);

        $attempt = aiactivities_get_attempt($record, (int)$user->id, 8);
        $this->assertSame('', aiactivities_player_state((string)$attempt->progressjson));
        $state = json_encode(['v' => 1, 'attempt' => 1, 'order' => ['q1', 'q2'], 'idx' => 1,
            'results' => ['q1' => ['id' => 'q1']], 'elapsedMs' => 0, 'done' => false, 'best' => 0]);

        $this->assertTrue(aiactivities_save_player_state($record, (int)$attempt->id, $state, null)['ok']);
        $this->assertFalse(aiactivities_save_player_state($record, (int)$attempt->id, '{"progress":1}', null)['ok']);
        // An oversized body is refused whatever it holds.
        $this->assertFalse(aiactivities_save_player_state($record, (int)$attempt->id, str_repeat(' ', 500001), null)['ok']);
        $saved = $DB->get_record('aiactivities_attempts', ['id' => $attempt->id]);
        $this->assertSame($state, aiactivities_player_state((string)$saved->progressjson));
        $this->assertEquals(1, $saved->completedcount);
        $this->assertEquals(0, $saved->status);

        aiactivities_save_player_state($record, (int)$attempt->id, '', ['complete' => true, 'score' => 75]);
        aiactivities_save_player_state($record, (int)$attempt->id, '', ['complete' => false, 'score' => 0]);
        aiactivities_save_player_state($record, (int)$attempt->id, '', ['complete' => true, 'score' => 50]);
        $saved = $DB->get_record('aiactivities_attempts', ['id' => $attempt->id]);
        $this->assertEquals(1, $saved->status);
        $this->assertEquals(75, (float)$saved->score);

        // Somebody else's attempt is refused.
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $this->assertFalse(aiactivities_save_player_state($record, (int)$attempt->id, $state, null)['ok']);
    }

    /**
     * The engine request carries the teacher's choices.
     */
    public function test_engine_request(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/aiactivities/lib.php');
        $this->resetAfterTest();
        $req = aiactivities_engine_request(str_repeat('Safety content. ', 10), [
            'language' => 'en-AU', 'activitycount' => 6, 'activitytypes' => ['matching', 'flashcards'],
            'scenariomode' => true, 'scenario' => ['scenarioIndustry' => 'Mining', 'scenarioJobRoles' => 'Driller'],
        ]);
        $this->assertSame('pick', $req['typeMode']);
        $this->assertSame(['matching', 'flashcards'], $req['types']);
        $this->assertSame('Australian English', $req['language']);
        $this->assertSame('Mining', $req['industry']);
        $this->assertSame('Driller', $req['jobTitle']);
        $this->assertSame('scenario', $req['styles'][0]['style']);
        $all = aiactivities_engine_request('x', ['activitycount' => 5]);
        $this->assertSame('ai', $all['typeMode']);
        $this->assertSame(['flashcards'], $all['extras']);
    }

    /**
     * The learner AI notice: the site setting applies to every activity; a teacher may hide it on one when allowed.
     */
    public function test_learner_notice_switches(): void {
        $this->resetAfterTest();
        $on = (object)['playersettings' => ''];
        $off = (object)['playersettings' => json_encode(['aiNotice' => false])];
        $ra = \mod_aiactivities\local\responsible_ai::class;
        $this->assertTrue($ra::learner_notice_shown($on));
        $this->assertFalse($ra::learner_notice_shown($off));
        set_config('learnernotice_teacheroff', 0, 'mod_aiactivities');
        $this->assertTrue($ra::learner_notice_shown($off));
        set_config('learnernotice', 0, 'mod_aiactivities');
        $this->assertFalse($ra::learner_notice_shown($on));
    }

    /**
     * Own-AI writing uses the engine's prompt and checks, with one repair round.
     */
    public function test_own_ai_writes_through_the_engine(): void {
        $this->resetAfterTest();
        $engine = \mod_aiactivities\local\byok\engine::class;
        $calls = [];
        $engine::$enginecall = function (string $path, array $body) use (&$calls) {
            $calls[] = $path;
            if ($path === '/api/aiactivities-engine/prompt') {
                return ['system' => 'SYS', 'user' => 'USER', 'repairIntro' => 'Fix:'];
            }
            $good = ['id' => 'q1', 'type' => 'true_false', 'prompt' => 'True?', 'statement' => 'PPE is last', 'answer' => true];
            return $body['answer'] === 'first'
                ? ['quiz' => ['title' => 'T', 'description' => '', 'questions' => [$good]], 'problems' => ['Question q2: bad']]
                : ['quiz' => ['title' => 'T', 'description' => '', 'questions' => [$good, ['id' => 'q2'] + $good]],
                    'problems' => []];
        };
        $answers = ['first', 'second'];
        $users = [];
        $engine::$aicall = function (string $system, string $user) use (&$answers, &$users) {
            $users[] = $user;
            return array_shift($answers);
        };
        $result = $engine::generate(['format' => 'quiz', 'engine' => ['sourceText' => 'Some text', 'numQuestions' => 2,
            'typeMode' => 'ai', 'extras' => ['flashcards']]]);
        $engine::$enginecall = null;
        $engine::$aicall = null;
        $this->assertTrue($result['ok']);
        $this->assertCount(2, $result['activities']);
        $check = '/api/aiactivities-engine/check';
        $this->assertSame(['/api/aiactivities-engine/prompt', $check, $check], $calls);
        $this->assertStringContainsString('Question q2: bad', $users[1]);
    }
}
