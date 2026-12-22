<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_solo;

use core_ai\aiactions\generate_text;
use GuzzleHttp\Psr7\Response;
use mod_solo\local\aiprompts;
use mod_solo_external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * AI grade and feedback instructions: presets, placeholders and the settings they are filled from.
 *
 * @package    mod_solo
 * @copyright  2026 Justin Hunt (poodllsupport@gmail.com)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(utils::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(mod_solo_external::class)]
final class aiinstructions_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Instructions as process_attempt() builds them.
     *
     * @param string $markscheme
     * @param string $feedbackscheme
     * @param string $feedbacklanguage
     * @return \stdClass
     */
    private function instructions(string $markscheme, string $feedbackscheme = '', string $feedbacklanguage = 'en-US'): \stdClass {
        return (object) [
            'feedbackscheme' => $feedbackscheme,
            'feedbacklanguage' => $feedbacklanguage,
            'markscheme' => $markscheme,
            'maxmarks' => 100,
            'questiontext' => 'What did you do yesterday?',
            'modeltext' => '',
        ];
    }

    /**
     * Activity settings that every placeholder can be filled from.
     *
     * @return \stdClass
     */
    private function source(): \stdClass {
        return (object) [
            'speakingtopic' => '<p>Describe your <b>kitchen</b></p>',
            'modelanswer' => 'My kitchen is small.',
            'targetwords' => "kettle, fridge\noven,,kettle\r\n sink ",
            'gradewordgoal' => '40',
            'aidata1' => 'There is a red kettle.',
            'aidata2' => 'The window is open.',
            'targetlevel' => 'A1',
        ];
    }

    /**
     * Instructions that use no placeholder. They must reach the AI exactly as before placeholders existed.
     *
     * @return array
     */
    public static function no_placeholder_provider(): array {
        return [
            'site default' => ['Deduct two marks for each grammar mistake.', 'Explain each grammar mistake simply.'],
            'empty' => ['', ''],
            'json in the text' => ['Return {"marks":5} for each sentence.', 'Use {curly braces} freely.'],
            'near misses' => ['Talk about {Topic} at {level', 'Use {ai data 1} and {feedback_language}.'],
            'html' => ['<p>Give <b>10</b> marks.</p>', "Line one\r\nLine two"],
        ];
    }

    /**
     * Instructions without placeholders are not changed, so the prompt sent is byte for byte what it was.
     *
     * @dataProvider no_placeholder_provider
     * @param string $markscheme
     * @param string $feedbackscheme
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('no_placeholder_provider')]
    public function test_instructions_without_placeholders_are_unchanged(string $markscheme, string $feedbackscheme): void {
        foreach (['ja-JP', 'en-GB', ''] as $feedbacklanguage) {
            $instructions = $this->instructions($markscheme, $feedbackscheme, $feedbacklanguage);
            $before = clone $instructions;
            foreach ([$this->source(), new \stdClass()] as $source) {
                $prepared = utils::prepare_ai_instructions($instructions, $source, 'en-US');
                $this->assertEquals($before, $prepared);
                $this->assertSame(
                    aiprompts::autograde('I go home.', $before, 'en-US', true),
                    aiprompts::autograde('I go home.', $prepared, 'en-US', true)
                );
            }
            $this->assertEquals($before, $instructions);
        }
    }

    public function test_each_placeholder_is_filled_in(): void {
        $markscheme = 'T=[{topic}] M=[{model answer}] W=[{target words}] G=[{word goal}] D1=[{ai data1}] D2=[{ai data2}]';
        $feedbackscheme = 'L=[{level}] F=[{feedback language}] T=[{topic}]';
        $instructions = $this->instructions($markscheme, $feedbackscheme, 'ja-JP');
        $prepared = utils::prepare_ai_instructions($instructions, $this->source(), 'en-US');

        $this->assertSame(
            'T=[Describe your kitchen] M=[My kitchen is small.] W=[kettle, fridge, oven, sink] G=[40] '
                . 'D1=[There is a red kettle.] D2=[The window is open.]',
            $prepared->markscheme
        );
        $this->assertSame('L=[A1] F=[Japanese] T=[Describe your kitchen]', $prepared->feedbackscheme);
        // Everything else is kept, and the instructions passed in are not changed.
        $this->assertSame('ja-JP', $prepared->feedbacklanguage);
        $this->assertSame(100, $prepared->maxmarks);
        $this->assertSame('What did you do yesterday?', $prepared->questiontext);
        $this->assertSame($markscheme, $instructions->markscheme);
    }

    public function test_pre_a1_uses_its_label(): void {
        $source = (object) ['targetlevel' => 'PREA1'];
        $prepared = utils::prepare_ai_instructions($this->instructions('Level {level}.'), $source, 'en-US');
        $this->assertSame('Level Pre-A1.', $prepared->markscheme);
    }

    public function test_placeholders_are_filled_in_once(): void {
        // A setting that itself contains a placeholder is not filled in again.
        $source = (object) ['aidata1' => 'About {topic}', 'speakingtopic' => 'Pets'];
        $prepared = utils::prepare_ai_instructions($this->instructions('[{ai data1}] [{topic}]'), $source, 'en-US');
        $this->assertSame('[About {topic}] [Pets]', $prepared->markscheme);
    }

    public function test_missing_and_empty_settings_are_the_same(): void {
        $text = 'T=[{topic}] M=[{model answer}] W=[{target words}] G=[{word goal}] D=[{ai data1}{ai data2}] L=[{level}]';
        $expected = 'T=[] M=[] W=[] G=[0] D=[] L=[]';
        $sources = [
            'missing' => new \stdClass(),
            'null' => (object) array_fill_keys(array_keys((array) $this->source()), null),
            'empty' => (object) array_fill_keys(array_keys((array) $this->source()), ''),
            'unknown level' => (object) ['targetlevel' => 'Z9'],
        ];
        foreach ($sources as $name => $source) {
            $prepared = utils::prepare_ai_instructions($this->instructions($text, $text), $source, 'en-US');
            $this->assertSame($expected, $prepared->markscheme, $name);
            $this->assertSame($expected, $prepared->feedbackscheme, $name);
        }
    }

    /**
     * Feedback language settings and what {feedback language} becomes.
     *
     * @return array
     */
    public static function feedback_language_provider(): array {
        return [
            'another language' => ['ja-JP', 'en-US', 'Japanese'],
            'same language' => ['en-US', 'en-US', 'easy English'],
            'same language, another country' => ['en-GB', 'en-US', 'easy English'],
            'underscore code' => ['en_AU', 'en-US', 'easy English'],
            'not set' => ['', 'en-US', 'easy English'],
            'the activity language option' => ['0', 'ja-JP', 'easy Japanese'],
            'another activity language' => ['fr-FR', 'ja-JP', 'French'],
            'no activity language' => ['ja-JP', '', 'Japanese'],
            'nothing set' => ['', '', 'English'],
            'null' => [null, null, 'English'],
        ];
    }

    /**
     * What {feedback language} becomes for each feedback language setting.
     *
     * @dataProvider feedback_language_provider
     * @param string|null $feedbacklanguage
     * @param string|null $targetlanguage
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('feedback_language_provider')]
    public function test_feedback_language_for_prompt(?string $feedbacklanguage, ?string $targetlanguage, string $expected): void {
        $this->assertSame($expected, utils::fetch_feedback_language_for_prompt($feedbacklanguage, $targetlanguage));
    }

    public function test_feedback_language_adds_no_sentence_of_its_own(): void {
        // Unlike MiniLesson, nothing is added when the instructions do not ask for the feedback language.
        $instructions = $this->instructions('Give 10 marks per sentence. {topic}', 'Explain mistakes.', 'en-US');
        $prepared = utils::prepare_ai_instructions($instructions, (object) ['speakingtopic' => 'Pets'], 'en-US');
        $this->assertSame('Explain mistakes.', $prepared->feedbackscheme);
        $this->assertStringNotContainsString('easy', aiprompts::autograde('Hi.', $prepared, 'en-US', true));
    }

    public function test_find_placeholders(): void {
        $this->assertSame([], utils::find_ai_placeholders(null));
        $this->assertSame([], utils::find_ai_placeholders('{Topic} {topic {level }'));
        $this->assertSame(['{topic}', '{level}'], utils::find_ai_placeholders('{level} then {topic} and {topic}'));
    }

    public function test_validation_asks_for_each_empty_setting(): void {
        $data = [
            'markscheme' => 'For {topic}, {model answer} and {target words}.',
            'feedbackscheme' => 'Use {ai data1}, {ai data2} and {level}. Aim for {word goal} in {feedback language}.',
            'speakingtopic' => '',
            'modelanswer' => ' ',
            'targetwords' => '',
            'aidata1' => '',
            'aidata2' => "\n",
            'targetlevel' => '',
        ];
        $errors = utils::validate_ai_settings($data);
        $this->assertSame(['markscheme', 'feedbackscheme'], array_keys($errors));
        foreach (['{topic}', '{model answer}', '{target words}'] as $placeholder) {
            $this->assertStringContainsString($placeholder, $errors['markscheme']);
        }
        foreach (['{ai data1}', '{ai data2}', '{level}'] as $placeholder) {
            $this->assertStringContainsString($placeholder, $errors['feedbackscheme']);
        }
        // The placeholders {word goal} and {feedback language} always have a value.
        $this->assertStringNotContainsString('{word goal}', $errors['feedbackscheme']);
        $this->assertStringNotContainsString('{feedback language}', $errors['feedbackscheme']);
        $this->assertStringContainsString(get_string('aidata1', constants::M_COMPONENT), $errors['feedbackscheme']);

        // Filled in, there is nothing to say.
        $filled = array_merge($data, (array) $this->source());
        $this->assertSame([], utils::validate_ai_settings($filled));
    }

    public function test_validation_without_placeholders_or_their_settings(): void {
        // No placeholders: empty settings do not matter.
        $this->assertSame([], utils::validate_ai_settings([
            'markscheme' => 'Deduct two marks for each grammar mistake.',
            'feedbackscheme' => 'Explain each grammar mistake simply.',
            'aidata1' => '',
            'targetlevel' => '',
        ]));
        // A setting that is not in the form is not checked.
        $this->assertSame([], utils::validate_ai_settings(['markscheme' => 'Use {ai data1}.']));
    }

    public function test_validation_rejects_an_unknown_level(): void {
        $this->assertArrayHasKey('targetlevel', utils::validate_ai_settings(['targetlevel' => 'Z9']));
        $this->assertSame([], utils::validate_ai_settings(['targetlevel' => 'PREA1']));
        $this->assertSame([], utils::validate_ai_settings(['targetlevel' => '']));
    }

    public function test_presets(): void {
        $this->setAdminUser();
        // The site's presets are named in pairs: grade and feedback preset N are for the same task.
        $grading = utils::get_aiprompt_options('grading');
        $feedback = utils::get_aiprompt_options('feedback');
        $this->assertSame('--', $grading[0]);
        $this->assertCount(6, $grading);
        $this->assertSame($grading, $feedback);
        $this->assertSame(get_config(constants::M_COMPONENT, 'markscheme'), utils::get_aiprompt_text('grading', 1));
        $this->assertSame(get_config(constants::M_COMPONENT, 'feedbackscheme'), utils::get_aiprompt_text('feedback', 1));
        for ($i = 2; $i <= 5; $i++) {
            foreach (['grading', 'feedback'] as $type) {
                $text = utils::get_aiprompt_text($type, $i);
                $this->assertNotEmpty(utils::find_ai_placeholders($text), "$type $i");
            }
        }

        // An empty slot is not offered, and a named one is.
        set_config('gradingpromptheading_7', 'Mine', constants::M_COMPONENT);
        set_config('gradingprompt_7', 'Give {word goal} marks.', constants::M_COMPONENT);
        $grading = utils::get_aiprompt_options('grading');
        $this->assertSame('Mine', $grading[7]);
        $this->assertArrayNotHasKey(6, $grading);
        $this->assertSame('Give {word goal} marks.', utils::get_aiprompt_text('grading', 7));

        // Nothing outside the presets can be read.
        $this->assertSame('', utils::get_aiprompt_text('grading', 0));
        $this->assertSame('', utils::get_aiprompt_text('grading', constants::MAX_AI_PROMPTS + 1));
        $this->assertSame('', utils::get_aiprompt_text('apisecret', 1));
    }

    public function test_preset_fragment_needs_manage_activities(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/solo/lib.php');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $context = \context_course::instance($course->id);
        $args = ['context' => $context, 'promptid' => 2, 'prompttype' => 'feedback'];

        $this->setUser($gen->create_and_enrol($course, 'editingteacher'));
        $this->assertSame(utils::get_aiprompt_text('feedback', 2), mod_solo_output_fragment_ai_prompt($args));

        $this->setUser($gen->create_and_enrol($course, 'student'));
        $this->expectException(\required_capability_exception::class);
        mod_solo_output_fragment_ai_prompt($args);
    }

    public function test_new_fields_are_in_the_schema(): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table(constants::M_TABLE);
        foreach (['aidata1', 'aidata2', 'targetlevel'] as $field) {
            $this->assertTrue($dbman->field_exists($table, $field), $field);
        }
        // An activity made before these settings existed, or without them, has them empty.
        $solo = $this->getDataGenerator()->create_module('solo', ['course' => $this->getDataGenerator()->create_course()->id]);
        $record = $DB->get_record(constants::M_TABLE, ['id' => $solo->id]);
        $this->assertEmpty($record->aidata1);
        $this->assertEmpty($record->aidata2);
        $this->assertEmpty($record->targetlevel);
    }

    /**
     * Back up one activity, optionally change the backup, and restore it into a new course.
     *
     * @param int $cmid
     * @param callable|null $changexml given the text of solo.xml, returns the text to restore
     * @return \stdClass the restored solo record
     */
    private function backup_and_restore(int $cmid, ?callable $changexml = null): \stdClass {
        global $CFG, $DB, $USER;
        $bc = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        if ($changexml) {
            $xmlfile = $CFG->backuptempdir . '/' . $backupid . '/activities/solo_' . $cmid . '/solo.xml';
            $this->assertFileExists($xmlfile);
            file_put_contents($xmlfile, $changexml(file_get_contents($xmlfile)));
        }

        $newcourse = $this->getDataGenerator()->create_course();
        $rc = new \restore_controller(
            $backupid,
            $newcourse->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id,
            \backup::TARGET_EXISTING_ADDING
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        $restored = $DB->get_records(constants::M_TABLE, ['course' => $newcourse->id]);
        $this->assertCount(1, $restored);
        return reset($restored);
    }

    public function test_backup_and_restore_keep_the_settings(): void {
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $solo = $this->getDataGenerator()->create_module('solo', [
            'course' => $course->id,
            'markscheme' => 'Compare with {ai data1} at {level}.',
            'feedbackscheme' => 'Explain {ai data2}.',
            'aidata1' => 'The picture shows a cat.',
            'aidata2' => 'Two dogs & a <bird>',
            'targetlevel' => 'B2',
        ]);
        $restored = $this->backup_and_restore($solo->cmid);
        $this->assertSame('Compare with {ai data1} at {level}.', $restored->markscheme);
        $this->assertSame('Explain {ai data2}.', $restored->feedbackscheme);
        $this->assertSame('The picture shows a cat.', $restored->aidata1);
        $this->assertSame('Two dogs & a <bird>', $restored->aidata2);
        $this->assertSame('B2', $restored->targetlevel);
    }

    public function test_an_older_backup_without_the_settings_restores(): void {
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $solo = $this->getDataGenerator()->create_module('solo', [
            'course' => $course->id,
            'aidata1' => 'Gone',
            'targetlevel' => 'A2',
        ]);
        $restored = $this->backup_and_restore($solo->cmid, function (string $xml): string {
            $old = preg_replace('~\s*<(aidata1|aidata2|targetlevel)(>.*?</\1>|\s*/>)~s', '', $xml);
            $this->assertStringNotContainsString('<aidata1', $old);
            $this->assertStringNotContainsString('<targetlevel', $old);
            return $old;
        });
        $this->assertEmpty($restored->aidata1);
        $this->assertEmpty($restored->aidata2);
        $this->assertEmpty($restored->targetlevel);
    }

    /**
     * Turn on core's OpenAI provider for grading, and give Solo a Cloud Poodll token so nothing asks for one.
     *
     * @param array $history filled in with each request as it is sent
     * @return \GuzzleHttp\Handler\MockHandler to queue the replies on
     */
    private function use_openai(array &$history): \GuzzleHttp\Handler\MockHandler {
        global $CFG;
        if (
            !class_exists(\core_ai\manager::class) || $CFG->branch < 500
                || !in_array('openai', \core_plugin_manager::standard_plugins_list('aiprovider') ?: [])
        ) {
            $this->markTestSkipped('Needs the Moodle 5.0+ core AI subsystem and aiprovider_openai.');
        }
        $provider = \core\di::get(\core_ai\manager::class)->create_provider_instance(
            classname: '\aiprovider_openai\provider',
            name: 'openai',
            enabled: true,
            config: ['apikey' => '123'],
            actionconfig: [generate_text::class => ['enabled' => true, 'settings' => [
                'model' => 'gpt-4o',
                'endpoint' => 'https://api.openai.com/v1/chat/completions',
                'systeminstruction' => '',
            ]]],
        );
        set_config('aiaction_' . aimanager::OPTION_GRADE_STUDENT_SUBMISSION, (string) $provider->id, constants::M_COMPONENT);

        set_config('apiuser', 'testuser', constants::M_COMPONENT);
        $cache = \cache::make_from_params(\cache_store::MODE_APPLICATION, constants::M_COMPONENT, 'token');
        $cache->set('recentpoodlltoken', (object) ['token' => 'testtoken', 'validuntil' => 0]);
        $cache->set('recentpoodlluser', 'testuser');

        ['mock' => $mock] = $this->get_mocked_http_client($history);
        return $mock;
    }

    /**
     * An OpenAI reply.
     *
     * @param string $text what the model wrote
     * @return Response
     */
    private function reply(string $text): Response {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'chatcmpl-1',
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20],
            'system_fingerprint' => 'fp_1',
        ]));
    }

    /**
     * The prompt in a recorded request.
     *
     * @param array $history
     * @param int $index
     * @return string
     */
    private function sent(array $history, int $index): string {
        $body = json_decode((string) $history[$index]['request']->getBody(), true);
        return end($body['messages'])['content'];
    }

    public function test_grading_an_attempt_fills_in_the_placeholders(): void {
        global $DB;
        $this->setAdminUser();
        $history = [];
        $mock = $this->use_openai($history);
        $mock->append($this->reply('{"correctedtext": "My kitchen is big.", "marks": 70, "feedback": ["Good."]}'));

        set_config('setnativelanguage', 1, constants::M_COMPONENT);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        // A written activity: prepare, transcribe, model. No recording, so no transcripts to wait for.
        $solo = $gen->create_module('solo', [
            'course' => $course->id,
            'activitysteps' => constants::M_SEQ_PTM,
            'ttslanguage' => 'en-US',
            'feedbacklanguage' => 'en-US',
            'speakingtopic' => '<p>Describe your kitchen</p>',
            'markscheme' => 'Topic: [{topic}]. Facts: [{ai data1}]. Level: [{level}].',
            'feedbackscheme' => 'Give feedback in {feedback language}.',
            'aidata1' => 'There is a red kettle.',
            'targetlevel' => 'A1',
        ]);
        $student = $gen->create_and_enrol($course, 'student');
        // The student's own language overrides the activity's feedback language.
        set_user_preference(constants::NATIVELANG_PREF, 'ja', $student);
        $text = 'My kitchen is big.';
        $id = $DB->insert_record(constants::M_ATTEMPTSTABLE, (object) ['solo' => $solo->id, 'userid' => $student->id,
            'selftranscript' => $text, 'timecreated' => time(), 'timemodified' => time(),
            'createdby' => $student->id, 'modifiedby' => $student->id]);
        $attempt = $DB->get_record(constants::M_ATTEMPTSTABLE, ['id' => $id], '*', MUST_EXIST);
        $module = $DB->get_record(constants::M_TABLE, ['id' => $solo->id], '*', MUST_EXIST);

        utils::process_attempt($module, $attempt, \context_module::instance($solo->cmid)->id, $solo->cmid);

        $this->assertNotEmpty($history);
        $prompt = $this->sent($history, 0);
        $this->assertStringContainsString('Topic: [Describe your kitchen]. Facts: [There is a red kettle.]. Level: [A1].', $prompt);
        $this->assertStringContainsString('Give feedback in Japanese.', $prompt);
        $this->assertStringNotContainsString('{', preg_replace('~\{"submittedtext".*?\}~', '', $prompt));
        $this->assertEquals(70, $DB->get_field(constants::M_ATTEMPTSTABLE, 'aigrade', ['id' => $id]));
        // What is stored is the teacher's text, with its placeholders.
        $this->assertSame(
            'Topic: [{topic}]. Facts: [{ai data1}]. Level: [{level}].',
            $DB->get_field(constants::M_TABLE, 'markscheme', ['id' => $solo->id])
        );
    }

    public function test_evaluate_fills_in_the_form_values(): void {
        $this->setAdminUser();
        $history = [];
        $mock = $this->use_openai($history);
        $mock->append($this->reply('{"correctedtext": "I like it.", "marks": 90, "feedback": ["Nice."]}'));
        $context = \context_course::instance($this->getDataGenerator()->create_course()->id);

        $result = mod_solo_external::fetch_ai_grade(
            'useast1',
            'en-US',
            '',
            'I like it.',
            100,
            'About [{topic}] at [{level}] using [{target words}] and [{ai data2}].',
            'Explain in {feedback language}.',
            'en-US',
            $context->id,
            'My town',
            '',
            'park, shop',
            50,
            '',
            'Unsaved data',
            'B1'
        );
        $result = \core_external\external_api::clean_returnvalue(mod_solo_external::fetch_ai_grade_returns(), $result);
        $this->assertEquals(90, $result['marks']);
        $prompt = $this->sent($history, 0);
        $this->assertStringContainsString('About [My town] at [B1] using [park, shop] and [Unsaved data].', $prompt);
        $this->assertStringContainsString('Explain in easy English.', $prompt);
    }

    public function test_evaluate_from_an_older_page_still_works(): void {
        $this->setAdminUser();
        $history = [];
        $mock = $this->use_openai($history);
        $mock->append($this->reply('{"correctedtext": "I like it.", "marks": 90, "feedback": ["Nice."]}'));
        $mock->append($this->reply('{"correctedtext": "I like it.", "marks": 80, "feedback": ["Nice."]}'));
        $context = \context_course::instance($this->getDataGenerator()->create_course()->id);

        // A page loaded before the update sends only the first nine parameters.
        $result = mod_solo_external::fetch_ai_grade(
            'useast1',
            'en-US',
            '',
            'I like it.',
            100,
            'Deduct two marks for each grammar mistake.',
            'Explain each grammar mistake simply.',
            'ja-JP',
            $context->id
        );
        $result = \core_external\external_api::clean_returnvalue(mod_solo_external::fetch_ai_grade_returns(), $result);
        $this->assertEquals(90, $result['marks']);
        $expected = aiprompts::autograde('I like it.', $this->instructions(
            'Deduct two marks for each grammar mistake.',
            'Explain each grammar mistake simply.',
            'ja-JP'
        ), 'en-US', true);
        $this->assertSame($expected, $this->sent($history, 0));

        // Placeholders with nothing to fill them become empty rather than reaching the AI as tokens.
        mod_solo_external::fetch_ai_grade(
            'useast1',
            'en-US',
            '',
            'I like it.',
            100,
            'About [{topic}].',
            'Explain.',
            'en-US',
            $context->id
        );
        $this->assertStringContainsString('About [].', $this->sent($history, 1));
    }
}
