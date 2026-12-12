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
 * The activity format of the LMS Labs player (2.0 and later), and the conversion from the 1.x format.
 *
 * From 2.0 a set is a list of questions in the scormquiz.app format: twenty types plus Flashcards,
 * each with a prompt, feedback, hint and the type's own answer data. Sets made before 2.0 (eight
 * types: cardselect, columnsort, categorysort, matching, ordering, flashcards, truefalseswipe,
 * fillinblank) are converted on upgrade, on restore and, as a safety net, whenever a set is read.
 *
 * @package    mod_aiactivities
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_format {
    /** Types from before 2.0. */
    public const LEGACY_TYPES = ['cardselect', 'columnsort', 'categorysort', 'matching', 'ordering', 'flashcards',
        'truefalseswipe', 'fillinblank'];

    /** The player's question styles. */
    public const STYLES = ['scenario', 'definition', 'explanation', 'calculation', 'case_study'];

    /** Bloom levels. */
    public const BLOOM = ['remember', 'understand', 'apply', 'analyse', 'evaluate', 'create'];

    /** Text fields every question has. */
    protected const COMMON_TEXT = ['prompt', 'hint', 'feedbackCorrect', 'feedbackIncorrect', 'sourceQuote'];

    /** Fields a teacher's edit may never change: drawings, pictures and narration stay as generated. */
    protected const KEPT_FIELDS = ['media', 'audioData', 'imagePrompt'];

    /**
     * Whether one activity is in the format from before 2.0.
     *
     * @param mixed $activity An activity.
     * @return bool
     */
    public static function is_legacy($activity): bool {
        if (!is_array($activity)) {
            return false;
        }
        // Matching, ordering and flashcards exist in both formats; only the new one has a prompt.
        return in_array((string)($activity['type'] ?? ''), self::LEGACY_TYPES, true) && !array_key_exists('prompt', $activity);
    }

    /**
     * Brings a stored set to the current format. Already-current activities are returned unchanged.
     *
     * @param mixed $activities The decoded set.
     * @return array The activities, as a list.
     */
    public static function normalise($activities): array {
        if (!is_array($activities)) {
            return [];
        }
        $out = [];
        $used = [];
        foreach (array_values($activities) as $i => $activity) {
            if (!is_array($activity)) {
                continue;
            }
            $q = self::is_legacy($activity) ? self::convert($activity, $i) : $activity;
            if ($q === null) {
                continue;
            }
            // Every question needs a unique id: the player keys answers by it.
            $id = trim((string)($q['id'] ?? ''));
            if ($id === '' || isset($used[$id])) {
                $n = count($out) + 1;
                $id = 'q' . $n;
                while (isset($used[$id])) {
                    $id = 'q' . (++$n);
                }
            }
            $used[$id] = true;
            $q['id'] = $id;
            $out[] = $q;
        }
        return $out;
    }

    /**
     * Converts one activity from before 2.0.
     *
     * @param array $a The old activity.
     * @param int $index Its position, for ids.
     * @return array|null The new question, or null when nothing usable is left.
     */
    public static function convert(array $a, int $index): ?array {
        $text = function ($v): string {
            return is_scalar($v) ? trim((string)$v) : '';
        };
        $title = $text($a['title'] ?? '');
        $question = $text($a['question'] ?? '');
        $q = [
            'id' => 'q' . ($index + 1),
            'type' => '',
            // A blank line in the question means scenario mode put a situation in front of it.
            'style' => strpos($question, "\n\n") !== false ? 'scenario' : 'definition',
            'bloom' => 'understand',
            'prompt' => $question !== '' ? $question : $title,
            'hint' => '',
            'feedbackCorrect' => get_string('legacy_feedback_correct', 'mod_aiactivities'),
            'feedbackIncorrect' => get_string('legacy_feedback_incorrect', 'mod_aiactivities'),
            'sourceQuote' => '',
            'mapping' => [],
        ];
        if (!empty($a['audioData']) && is_string($a['audioData'])) {
            $q['audioData'] = $a['audioData'];
        }
        if ($q['prompt'] === '') {
            $q['prompt'] = get_string('legacy_prompt_default', 'mod_aiactivities');
        }

        switch ((string)$a['type']) {
            case 'cardselect':
                $cards = array_values(array_filter((array)($a['cards'] ?? []), 'is_array'));
                $correct = (int)($a['correctIndex'] ?? 0);
                $explanations = array_values((array)($a['explanations'] ?? []));
                $options = [];
                foreach ($cards as $i => $card) {
                    $label = $text($card['label'] ?? '');
                    $desc = $text($card['description'] ?? '');
                    $options[] = [
                        'id' => chr(97 + $i),
                        'text' => $label !== '' && $desc !== '' ? $label . ': ' . $desc : ($label . $desc),
                        'correct' => $i === $correct,
                    ];
                }
                if (count($options) < 2 || !isset($options[$correct])) {
                    return null;
                }
                $q['type'] = 'single';
                $q['options'] = $options;
                $why = $text($explanations[$correct] ?? '');
                if ($why !== '') {
                    $q['feedbackCorrect'] = $why;
                    $q['feedbackIncorrect'] = $why;
                }
                return $q;

            case 'columnsort':
                $cards = [];
                foreach (array_values((array)($a['items'] ?? [])) as $i => $item) {
                    if (is_array($item) && $text($item['text'] ?? '') !== '') {
                        $cards[] = ['id' => 'k' . ($i + 1), 'text' => $text($item['text']),
                            'side' => strtoupper((string)($item['column'] ?? 'A')) === 'B' ? 'right' : 'left'];
                    }
                }
                if (count($cards) < 2) {
                    return null;
                }
                $q['type'] = 'swipe';
                $q['leftLabel'] = $text($a['columnA'] ?? '') ?: 'A';
                $q['rightLabel'] = $text($a['columnB'] ?? '') ?: 'B';
                $q['cards'] = $cards;
                return $q;

            case 'categorysort':
                $names = array_values(array_unique(array_filter(array_map($text, (array)($a['categories'] ?? [])))));
                $categories = [];
                $byname = [];
                foreach ($names as $i => $name) {
                    $categories[] = ['id' => 'c' . ($i + 1), 'name' => $name];
                    $byname[\core_text::strtolower($name)] = 'c' . ($i + 1);
                }
                $items = [];
                foreach (array_values((array)($a['items'] ?? [])) as $i => $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $cat = $item['category'] ?? '';
                    $cid = is_int($cat)
                        ? ($categories[$cat]['id'] ?? null)
                        : ($byname[\core_text::strtolower($text($cat))] ?? null);
                    if ($cid !== null && $text($item['text'] ?? '') !== '') {
                        $items[] = ['id' => 'i' . ($i + 1), 'text' => $text($item['text']), 'categoryId' => $cid];
                    }
                }
                if (count($categories) < 2 || count($items) < 2) {
                    return null;
                }
                $q['type'] = 'category_sort';
                $q['categories'] = $categories;
                $q['items'] = $items;
                return $q;

            case 'matching':
                $pairs = [];
                foreach (array_values((array)($a['pairs'] ?? [])) as $i => $pair) {
                    if (is_array($pair) && $text($pair['left'] ?? '') !== '' && $text($pair['right'] ?? '') !== '') {
                        $pairs[] = ['id' => 'p' . ($i + 1), 'left' => $text($pair['left']), 'right' => $text($pair['right'])];
                    }
                }
                if (count($pairs) < 2) {
                    return null;
                }
                $q['type'] = 'matching';
                $q['pairs'] = $pairs;
                return $q;

            case 'ordering':
                $steps = [];
                foreach (array_values((array)($a['items'] ?? [])) as $i => $item) {
                    $t = is_array($item) ? $text($item['text'] ?? '') : $text($item);
                    if ($t !== '') {
                        $steps[] = ['id' => 's' . ($i + 1), 'text' => $t];
                    }
                }
                if (count($steps) < 3) {
                    return null;
                }
                $q['type'] = 'ordering';
                $q['steps'] = $steps;
                return $q;

            case 'flashcards':
                $cards = [];
                foreach (array_values((array)($a['cards'] ?? [])) as $i => $card) {
                    if (is_array($card) && $text($card['front'] ?? '') !== '' && $text($card['back'] ?? '') !== '') {
                        $cards[] = ['id' => 'f' . ($i + 1), 'front' => $text($card['front']), 'back' => $text($card['back'])];
                    }
                }
                if (count($cards) < 2) {
                    return null;
                }
                $q['type'] = 'flashcards';
                $q['cards'] = $cards;
                return $q;

            case 'truefalseswipe':
                $cards = [];
                $why = [];
                foreach (array_values((array)($a['statements'] ?? [])) as $i => $st) {
                    if (is_array($st) && $text($st['text'] ?? '') !== '') {
                        $cards[] = ['id' => 'k' . ($i + 1), 'text' => $text($st['text']),
                            'side' => !empty($st['correct']) ? 'right' : 'left'];
                        if ($text($st['explanation'] ?? '') !== '') {
                            $why[] = $text($st['explanation']);
                        }
                    }
                }
                if (count($cards) < 2) {
                    return null;
                }
                $q['type'] = 'swipe';
                $q['leftLabel'] = get_string('false_label', 'mod_aiactivities');
                $q['rightLabel'] = get_string('true_label', 'mod_aiactivities');
                $q['cards'] = $cards;
                if ($why) {
                    $q['feedbackIncorrect'] = implode(' ', $why);
                }
                return $q;

            case 'fillinblank':
                $passage = $text($a['text'] ?? '');
                $blanks = array_values(array_filter((array)($a['blanks'] ?? []), 'is_array'));
                usort($blanks, function ($x, $y) {
                    return (int)($x['position'] ?? 0) <=> (int)($y['position'] ?? 0);
                });
                $gaps = [];
                $n = 0;
                $passage = preg_replace_callback('/_{2,}\s*(\d+)\s*_{2,}/', function () use (&$n) {
                    $n++;
                    return '[[' . $n . ']]';
                }, $passage);
                foreach ($blanks as $b) {
                    if ($text($b['answer'] ?? '') !== '') {
                        $gaps[] = ['answer' => $text($b['answer'])];
                    }
                }
                if ($n === 0 || $n !== count($gaps)) {
                    return null;
                }
                $q['type'] = 'drag_words';
                $q['passage'] = $passage;
                $q['gaps'] = $gaps;
                $q['distractors'] = array_values(array_filter(array_map($text, (array)($a['distractors'] ?? []))));
                return $q;
        }
        return null;
    }

    /**
     * Applies a teacher's edit to a stored question: text and answers may change; the type,
     * the id, drawings, pictures and narration stay as they were.
     *
     * @param array $stored The question as stored.
     * @param array $edited The question from the editor.
     * @return array The question to store.
     * @throws \moodle_exception When the edited question cannot be marked reliably.
     */
    public static function apply_edit(array $stored, array $edited): array {
        $q = self::clean($edited);
        $q['type'] = $stored['type'];
        $q['id'] = $stored['id'];
        foreach (self::KEPT_FIELDS as $f) {
            unset($q[$f]);
            if (array_key_exists($f, $stored)) {
                $q[$f] = $stored[$f];
            }
        }
        if (isset($stored['diagram']['svg'])) {
            // The drawing and the spot positions are kept; only the labels are editable.
            $targets = [];
            $edits = [];
            foreach ((array)($q['diagram']['targets'] ?? []) as $t) {
                if (is_array($t) && isset($t['id'])) {
                    $edits[(string)$t['id']] = $t;
                }
            }
            foreach ((array)$stored['diagram']['targets'] as $t) {
                $label = trim((string)($edits[(string)$t['id']]['label'] ?? $t['label']));
                $targets[] = ['id' => $t['id'], 'label' => $label !== '' ? $label : $t['label'], 'x' => $t['x'], 'y' => $t['y']];
            }
            $q['diagram'] = ['svg' => $stored['diagram']['svg'], 'targets' => $targets];
        }
        if ($stored['type'] === 'image_cards') {
            $byid = [];
            foreach ((array)$stored['options'] as $o) {
                $byid[(string)$o['id']] = $o;
            }
            $options = [];
            foreach ((array)($q['options'] ?? []) as $o) {
                if (is_array($o) && isset($byid[(string)($o['id'] ?? '')])) {
                    $options[] = ['imagePrompt' => $byid[(string)$o['id']]['imagePrompt'] ?? ''] + $o;
                }
            }
            $q['options'] = $options;
        }
        $problem = self::problem($q);
        if ($problem !== null) {
            throw new \moodle_exception('error_invalid_activity', 'mod_aiactivities', '', $problem);
        }
        return $q;
    }

    /**
     * Keeps only scalar text, numbers, booleans and lists of them, trimmed; strips tags from text.
     *
     * @param mixed $value
     * @return mixed
     */
    protected static function clean($value) {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::clean($v);
            }
            return $out;
        }
        if (is_string($value)) {
            return trim(clean_param($value, PARAM_TEXT));
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }
        return '';
    }

    /**
     * Why a question cannot be marked reliably, or null when it can. The same rules as the generator's repair step.
     *
     * @param array $q The question.
     * @return string|null A short reason for the teacher.
     */
    public static function problem(array $q): ?string {
        $s = fn($v) => is_string($v) ? trim($v) : '';
        $list = fn($k) => array_values(array_filter((array)($q[$k] ?? []), 'is_array'));
        if ($s($q['prompt'] ?? '') === '') {
            return get_string('problem_prompt', 'mod_aiactivities');
        }
        $filled = function (array $rows, array $keys) use ($s): bool {
            foreach ($rows as $r) {
                foreach ($keys as $k) {
                    if ($s($r[$k] ?? '') === '') {
                        return false;
                    }
                }
            }
            return true;
        };
        $correct = fn(array $rows) => count(array_filter($rows, fn($r) => !empty($r['correct'])));
        $gaps = fn() => preg_match_all('/\[\[\d+\]\]/', (string)($q['passage'] ?? ''));
        switch ($q['type']) {
            case 'single':
            case 'odd_one_out':
            case 'spot_mistake':
            case 'image_cards':
                $o = $list('options');
                $text = $q['type'] === 'image_cards' ? 'caption' : 'text';
                if (count($o) < 2 || !$filled($o, [$text])) {
                    return get_string('problem_options', 'mod_aiactivities');
                }
                return $correct($o) === 1 ? null : get_string('problem_one_correct', 'mod_aiactivities');
            case 'multiple':
                $o = $list('options');
                if (count($o) < 3 || !$filled($o, ['text'])) {
                    return get_string('problem_options', 'mod_aiactivities');
                }
                return $correct($o) >= 1 ? null : get_string('problem_some_correct', 'mod_aiactivities');
            case 'scenario':
                $o = $list('options');
                if (count($o) < 2 || !$filled($o, ['text'])) {
                    return get_string('problem_options', 'mod_aiactivities');
                }
                return count(array_filter($o, fn($r) => (float)($r['score'] ?? 0) === 1.0)) >= 1
                    ? null : get_string('problem_best_choice', 'mod_aiactivities');
            case 'true_false':
                return $s($q['statement'] ?? '') !== '' ? null : get_string('problem_statement', 'mod_aiactivities');
            case 'multi_true_false':
                $r = $list('statements');
                return count($r) >= 1 && $filled($r, ['text']) ? null : get_string('problem_rows', 'mod_aiactivities');
            case 'matching':
                $r = $list('pairs');
                if (count($r) < 2 || !$filled($r, ['left', 'right'])) {
                    return get_string('problem_rows', 'mod_aiactivities');
                }
                $rights = array_unique(array_map(fn($p) => \core_text::strtolower(trim($p['right'])), $r));
                return count($rights) === count($r) ? null : get_string('problem_unique_match', 'mod_aiactivities');
            case 'category_sort':
                $c = $list('categories');
                $i = $list('items');
                $ids = array_map(fn($x) => (string)($x['id'] ?? ''), $c);
                if (count($c) < 2 || !$filled($c, ['name']) || count($i) < 2 || !$filled($i, ['text'])) {
                    return get_string('problem_rows', 'mod_aiactivities');
                }
                foreach ($i as $item) {
                    if (!in_array((string)($item['categoryId'] ?? ''), $ids, true)) {
                        return get_string('problem_category', 'mod_aiactivities');
                    }
                }
                return null;
            case 'ordering':
                $r = $list('steps');
                return count($r) >= 3 && $filled($r, ['text']) ? null : get_string('problem_steps', 'mod_aiactivities');
            case 'fill_gap':
            case 'drag_words':
            case 'dropdown_gaps':
                $r = $list('gaps');
                if (!$gaps() || $gaps() !== count($r) || !$filled($r, ['answer'])) {
                    return get_string('problem_gaps', 'mod_aiactivities');
                }
                return null;
            case 'select_words':
                return preg_match('/\*\*(.+?)\*\*/', (string)($q['passage'] ?? ''))
                    ? null : get_string('problem_select', 'mod_aiactivities');
            case 'hotspot':
                $ids = array_map(fn($t) => (string)$t['id'], (array)($q['diagram']['targets'] ?? []));
                return in_array((string)($q['correctTargetId'] ?? ''), $ids, true)
                    ? null : get_string('problem_hotspot', 'mod_aiactivities');
            case 'label_diagram':
                return null;
            case 'slider':
                $min = (float)($q['min'] ?? 0);
                $max = (float)($q['max'] ?? 0);
                $ans = (float)($q['answer'] ?? 0);
                $step = (float)($q['step'] ?? 0);
                if (!($max > $min) || $ans < $min || $ans > $max || $step <= 0 || (float)($q['tolerance'] ?? 0) < 0) {
                    return get_string('problem_slider', 'mod_aiactivities');
                }
                return null;
            case 'risk_matrix':
                $l = (int)($q['likelihood'] ?? 0);
                $c = (int)($q['consequence'] ?? 0);
                return $l >= 1 && $l <= 5 && $c >= 1 && $c <= 5 && $s($q['hazard'] ?? '') !== ''
                    ? null : get_string('problem_rows', 'mod_aiactivities');
            case 'swipe':
                $r = $list('cards');
                $labels = $s($q['leftLabel'] ?? '') !== '' && $s($q['rightLabel'] ?? '') !== '';
                if (count($r) < 2 || !$filled($r, ['text']) || !$labels) {
                    return get_string('problem_rows', 'mod_aiactivities');
                }
                foreach ($r as $card) {
                    if (!in_array($card['side'] ?? '', ['left', 'right'], true)) {
                        return get_string('problem_rows', 'mod_aiactivities');
                    }
                }
                return null;
            case 'flashcards':
                $r = $list('cards');
                return count($r) >= 2 && $filled($r, ['front', 'back']) ? null : get_string('problem_rows', 'mod_aiactivities');
        }
        return get_string('problem_type', 'mod_aiactivities');
    }

    /**
     * The text read aloud for a question: its prompt, and for true/false its statement.
     *
     * @param array $q The question.
     * @return string
     */
    public static function narration_text(array $q): string {
        $parts = [trim((string)($q['prompt'] ?? ''))];
        if (($q['type'] ?? '') === 'true_false') {
            $parts[] = trim((string)($q['statement'] ?? ''));
        }
        return trim(implode(' ', array_filter($parts)));
    }
}
