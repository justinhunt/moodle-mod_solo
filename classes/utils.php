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
 * Grade Now for solo plugin
 *
 * @package    mod_solo
 * @copyright  2015 Justin Hunt (poodllsupport@gmail.com)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace mod_solo;

defined('MOODLE_INTERNAL') || die();

use mod_solo\constants;

require_once($CFG->dirroot . '/mod/solo/lib.php');


/**
 * Functions used generally across this mod
 *
 * @package    mod_solo
 * @copyright  2015 Justin Hunt (poodllsupport@gmail.com)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class utils
{
    /** @var int A cached streaming token is only handed out if it has at least this many seconds left. */
    const STREAMING_TOKEN_MINLIFE = 2 * MINSECS;
    /** @var int Longest transcript we ask the Poodll API to punctuate; its answer is capped, and a longer one
     * would come back cut short. */
    const PUNCTUATION_MAXWORDS = 900;
    /** @var int Longest streamed transcript text accepted with a recording, in characters. */
    const STREAMING_TEXT_MAXLENGTH = 100000;
    /** @var int Longest streamed word list (JSON) accepted with a recording, in bytes. */
    const STREAMING_WORDS_MAXLENGTH = 2000000;

    // Get the Cloud Poodll Server URL
    public static function get_cloud_poodll_server()
    {
        $conf = get_config(constants::M_COMPONENT);
        if (isset($conf->cloudpoodllserver) && !empty($conf->cloudpoodllserver)) {
            return 'https://' . $conf->cloudpoodllserver;
        } else {
            return 'https://' . constants::M_DEFAULT_CLOUDPOODLL;
        }
    }

    // are we willing and able to transcribe submissions?
    public static function can_transcribe($instance)
    {

        // we default to true
        // but it only takes one no ....
        $ret = true;

        // The regions that can transcribe
        switch ($instance->region) {
            default:
                $ret = true;
        }

        // if user disables ai, we do not transcribe
        if (!$instance->enableai) {
            $ret = false;
        }

        return $ret;
    }

    /**
     * Turn the word list from the in page streaming recorder into the transcript json the rest of Solo reads,
     * which is the AWS transcribe shape (results.items with start_time and end_time), the same as the server side
     * transcript. See aitranscriptutils::fetch_audio_points_json() and textanalyser::fetch_duration_from_transcript().
     *
     * @param string $streamingresults JSON array of {content, start_time, end_time, confidence}
     * @return string|false The transcript json, or false if the input is not a JSON array. An empty array is valid.
     */
    public static function parse_streaming_results($streamingresults)
    {
        if (!self::is_json($streamingresults)) {
            return false;
        }
        $words = json_decode($streamingresults);
        if (!is_array($words)) {
            return false;
        }

        $transcriptbits = [];
        $allitems = [];
        foreach ($words as $word) {
            if (!is_object($word) || !isset($word->content) || !is_string($word->content)) {
                continue;
            }
            $content = trim($word->content);
            if ($content === '') {
                continue;
            }
            $transcriptbits[] = $content;

            $processeditem = new \stdClass();
            // Confidence is a string in the server side transcript, so match that.
            $confidence = isset($word->confidence) ? (float) $word->confidence : 1;
            $processeditem->alternatives = [['content' => $content, 'confidence' => sprintf('%.4f', $confidence)]];
            $processeditem->start_time = '' . round(isset($word->start_time) ? (float) $word->start_time : 0, 3);
            $processeditem->end_time = '' . round(isset($word->end_time) ? (float) $word->end_time : 0, 3);
            // The streaming recogniser only hands back spoken words, never punctuation items.
            $processeditem->type = 'pronunciation';
            $allitems[] = $processeditem;
        }

        $ret = new \stdClass();
        $ret->jobName = "streaming";
        $ret->accountId = "streaming";
        $ret->results = [];
        $ret->status = 'COMPLETED';
        $ret->results['transcripts'] = [['transcript' => implode(' ', $transcriptbits)]];
        $ret->results['items'] = $allitems;
        return json_encode($ret);
    }

    /**
     * The transcript the in page streaming recorder sent with a recording, ready to store on the attempt.
     *
     * Only a stream that ended properly is used: 'complete' (the service confirmed it had sent everything) or
     * 'unconfirmed' (Azure, which has no such confirmation). An empty transcript from such a stream is a real result,
     * the student said nothing, and it grades as zero. Anything else means the stream failed, and nothing is returned,
     * so the attempt waits for the server side transcript of the uploaded audio instead.
     *
     * @param \stdClass $data The record step's submitted data (streamingtext, streamingtranscript, streamingstatus).
     * @return \stdClass|false transcript and jsontranscript, or false if there is no usable streamed transcript.
     */
    public static function fetch_streamed_transcript($data)
    {
        $status = isset($data->streamingstatus) && is_string($data->streamingstatus) ? $data->streamingstatus : '';
        if (!in_array($status, ['complete', 'unconfirmed', 'browser'])) {
            return false;
        }
        $text = isset($data->streamingtext) && is_string($data->streamingtext) ? $data->streamingtext : '';
        // The browser's own speech recognition cannot say why it heard nothing: the student may have said nothing,
        // or it may not handle this language. Storing nothing leaves the recording to the cloud transcript, which
        // takes a couple of minutes but cannot hand out a wrong zero. A cloud stream that ends properly is
        // different: an empty transcript there really is silence, and grades as zero.
        if ($status === 'browser' && trim($text) === '') {
            return false;
        }
        $words = isset($data->streamingtranscript) && is_string($data->streamingtranscript) ? $data->streamingtranscript : '[]';
        // A ten minute recording is well under these.
        if (\core_text::strlen($text) > self::STREAMING_TEXT_MAXLENGTH || strlen($words) > self::STREAMING_WORDS_MAXLENGTH) {
            return false;
        }

        $jsontranscript = self::parse_streaming_results($words);
        if ($jsontranscript === false) {
            // The words are malformed but the text is not: keep the text, without word timings.
            $jsontranscript = self::parse_streaming_results('[]');
        }

        $ret = new \stdClass();
        // Plain text only, on one line. Azure's text starts with a space.
        $ret->transcript = trim(preg_replace('/\s+/u', ' ', clean_param($text, PARAM_TEXT)));
        $ret->jsontranscript = $jsontranscript;
        // How long the recording was. Browser speech recognition reports no word timings, so this is where words
        // per minute comes from for those attempts.
        $rectime = isset($data->streamingrectime) ? (int) $data->streamingrectime : 0;
        $ret->rectime = ($rectime > 0 && $rectime < DAYSECS) ? $rectime : 0;
        return $ret;
    }


    // check if curl return from transcript url is valid
    public static function is_valid_transcript($transcript)
    {
        if ($transcript === false) {
            return false;
        }
        if (strpos($transcript, "<Error><Code>AccessDenied</Code>") > 0) {
            return false;
        }
        return true;
    }

    /**
     * Fetch a transcript file from S3.
     *
     * Moodle's curl returns its error message in place of the response when the request fails, and S3 answers
     * with an error document for a missing file or a server fault. Without this check a message such as
     * "Failed to connect to s3.amazonaws.com port 443" was stored and graded as the student's transcript.
     *
     * @param string $url
     * @return string|false the file contents, or false if the file could not be fetched
     */
    public static function fetch_from_s3($url) {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');
        $curl = new \curl();
        $result = $curl->get($url);
        $info = $curl->get_info();
        if ($curl->get_errno() || empty($info['http_code']) || $info['http_code'] != 200) {
            return false;
        }
        return $result;
    }

    public static function transcripts_are_ready_on_s3($attempt)
    {
        // If the audio filename is empty or wrong, its hopeless ...just return false.
        if (!$attempt->filename || empty($attempt->filename)) {
            return false;
        }
        $transcripturl = $attempt->filename . '.txt';
        // Fetch transcripts, and bail out of they are not ready or wrong.
        $transcript = self::fetch_from_s3($transcripturl);
        return self::is_valid_transcript($transcript);
    }

    public static function retrieve_transcripts_from_s3($attempt)
    {
        global $DB;

        // if the audio filename is empty or wrong, its hopeless ...just return false
        if (!$attempt->filename || empty($attempt->filename)) {
            return false;
        }

        $jsontranscripturl = $attempt->filename . '.json';
        $vtttranscripturl = $attempt->filename . '.vtt';
        $transcripturl = $attempt->filename . '.txt';
        // fetch transcripts, and bail out of they are not ready or wrong
        // A network failure or an S3 error leaves them unfetched, so the adhoc task tries again later.
        $jsontranscript = self::fetch_from_s3($jsontranscripturl);
        if (!self::is_valid_transcript($jsontranscript) || !is_array(json_decode($jsontranscript, true))) {
            return false;
        }

        $transcript = self::fetch_from_s3($transcripturl);
        if (!self::is_valid_transcript($transcript)) {
            return false;
        }

        // The subtitles are optional. Nothing reads them, and the streaming recorder's uploader does not ask for
        // them (subtitle=0), so its backup transcription never makes a .vtt. Requiring one left those attempts
        // waiting for a file that would never come. Keep it when the cloud made one, as the iframe recorder asks it to.
        $vtttranscript = self::fetch_from_s3($vtttranscripturl);
        if (!$vtttranscript || !self::is_valid_transcript($vtttranscript)) {
            $vtttranscript = '';
        }

        // If we got here, we have transcripts and we do not need to come back.
        // The json is truthy even if the speech was empty, the text may be empty. We allow an empty transcript.
        if ($jsontranscript && $transcript !== null && $transcript !== false) {
            $updateattempt = new \stdClass();
            $updateattempt->id = $attempt->id;
            $updateattempt->jsontranscript = $jsontranscript;
            $updateattempt->vtttranscript = $vtttranscript;
            $updateattempt->transcript = $transcript;
            $success = $DB->update_record(constants::M_ATTEMPTSTABLE, $updateattempt);

            if ($success) {
                $attempt->jsontranscript = $jsontranscript;
                $attempt->vtttranscript = $vtttranscript;
                $attempt->transcript = $transcript;

                // update auto transcript stats
                self::update_stats_for_autotranscript($attempt);

                // return attempt
                return $attempt;
            }
        }
        return false;
    }

    // fetch stats, one way or the other
    public static function update_stats_for_autotranscript($attempt)
    {
        global $DB;
        if ($attempt->selftranscript && $attempt->transcript) {
            // Do some stats work

        }
        return true;
    }



    // fetch lang server url, services incl. 'transcribe' , 'lm', 'lt', 'spellcheck'
    public static function fetch_lang_server_url($region, $service = 'transcribe')
    {
        switch ($region) {
            case 'useast1':
                $ret = 'https://useast.ls.poodll.com/';
                break;
            case 'ningxia':
                $ret = 'https://ningxia.ls.poodll.cn/';
                break;
            default:
                $ret = 'https://' . $region . '.ls.poodll.com/';
        }
        return $ret . $service;
    }

    // fetch self transcript parts
    public static function fetch_selftranscript_parts($attempt)
    {
        $sc = $attempt->selftranscript;
        if (!empty($sc)) {
            $items = preg_split('/[!?.]+(?![0-9])/', $sc);
            $items = array_filter($items);
            return $items;
        } else {
            return [];
        }
    }

    public static function fetch_sentence_stats($text, $stats, $language)
    {

        // count sentences
        $items = preg_split('/[!?.]+(?![0-9])/', $text);
        $items = array_filter($items);
        $sentencecount = count($items);

        // longest sentence length
        // average sentence length
        $longestsentence = 1;
        $averagesentence = 1;
        $totallengths = 0;
        foreach ($items as $sentence) {
            $length = self::mb_count_words($sentence, $language);
            if ($length > $longestsentence) {
                $longestsentence = $length;
            }
            $totallengths += $length;
        }
        if ($totallengths > 0 && $sentencecount > 0) {
            $averagesentence = round($totallengths / $sentencecount);
        }

        // return values
        $stats->avturn = $averagesentence;
        $stats->longestturn = $longestsentence;
        return $stats;
    }

    public static function is_english($language)
    {
        $ret = strpos($language, 'en') === 0;
        return $ret;
    }

    // TO DO - remove this function, it is now in textanalyser
    public static function fetch_word_stats($text, $language, $stats)
    {

        // prepare data
        $isenglish = self::is_english($language);
        $items = \core_text::strtolower($text);
        $items = self::mb_count_words($items, $language, 1);
        $items = array_unique($items);

        // unique words
        $uniquewords = count($items);

        // long words
        $longwords = 0;
        foreach ($items as $item) {
            if ($isenglish) {
                if (self::count_syllables($item) > 2) {
                    $longwords++;
                }
            } else {
                if (\core_text::strlen($item) > 5) {
                    $longwords++;
                }
            }
        }

        // return results
        $stats->uniquewords = $uniquewords;
        $stats->longwords = $longwords;
        return $stats;
    }

    public static function mb_count_words($string, $language, $format = 0)
    {

        // wordcount will be different for different languages
        switch ($language) {
            // arabic
            case constants::M_LANG_ARAE:
            case constants::M_LANG_ARSA:
                // remove double spaces and count spaces remaining to estimate words
                $string = preg_replace('!\s+!', ' ', $string);
                switch ($format) {

                    case 1:
                        $ret = explode(' ', $string);
                        break;
                    case 0:
                    default:
                        $ret = substr_count($string, ' ') + 1;
                }

                break;
            // others
            default:
                $words = diff::fetchWordArray($string);
                $wordcount = count($words);
                // $wordcount = str_word_count($string,$format);
                switch ($format) {

                    case 1:
                        $ret = $words;
                        break;
                    case 0:
                    default:
                        $ret = $wordcount;
                }

        }

        return $ret;
    }

    /**
     * count_syllables
     *
     * based on: https://github.com/e-rasvet/sassessment/blob/master/lib.php
     */
    public static function count_syllables($word)
    {
        // https://github.com/vanderlee/phpSyllable (multilang)
        // https://github.com/DaveChild/Text-Statistics (English only)
        // https://pear.php.net/manual/en/package.text.text-statistics.intro.php
        // https://pear.php.net/package/Text_Statistics/docs/latest/__filesource/fsource_Text_Statistics__Text_Statistics-1.0.1TextWord.php.html
        $str = strtoupper($word);
        $oldlen = strlen($str);
        if ($oldlen < 2) {
            $count = 1;
        } else {
            $count = 0;

            // detect syllables for double-vowels
            $vowels = [
                'AA',
                'AE',
                'AI',
                'AO',
                'AU',
                'EA',
                'EE',
                'EI',
                'EO',
                'EU',
                'IA',
                'IE',
                'II',
                'IO',
                'IU',
                'OA',
                'OE',
                'OI',
                'OO',
                'OU',
                'UA',
                'UE',
                'UI',
                'UO',
                'UU'
            ];
            $str = str_replace($vowels, '', $str);
            $newlen = strlen($str);
            $count += (($oldlen - $newlen) / 2);

            // detect syllables for single-vowels
            $vowels = ['A', 'E', 'I', 'O', 'U'];
            $str = str_replace($vowels, '', $str);
            $oldlen = $newlen;
            $newlen = strlen($str);
            $count += ($oldlen - $newlen);

            // adjust count for special last char
            switch (substr($str, -1)) {
                case 'E':
                    $count--;
                    break;
                case 'Y':
                    $count++;
                    break;
            }
            ;
        }
        return $count;
    }


    public static function fetch_targetwords($targetwords)
    {
        $targetwordsarray = [];
        // if no target words just exit
        if (empty($targetwords)) {
            return $targetwordsarray;
        }
        // split on PHP_EOL or comma
        $separator = "/(,|" . PHP_EOL . ")/"; // Regular expression to match a comma or PHP_EOL
        $result = preg_split($separator, $targetwords, -1, PREG_SPLIT_NO_EMPTY);
        if ($result && count($result) > 0) {
            // remove duplicates and reindex array so there are no gaps
            $targetwordsarray = array_values(array_unique($result));
        }

        return $targetwordsarray;
    }

    /*
     * 2023/5/13 TO DO: remove unneeded AI transcript constructer and edited self-transcript ... it can not be empty or edited
     */
    public static function process_attempt($moduleinstance, $attempt, $contextid, $cmid, $trace = false)
    {
        global $DB;

        $cm = get_coursemodule_from_id(constants::M_MODNAME, $cmid, 0, false, MUST_EXIST);
        $attempthelper = new \mod_solo\attempthelper($cm);
        $requiresgrading = ($attempt->grade == 0 && $attempt->manualgraded == 0);

        // if we do not have a self transcript, and yet we require a self transcript,
        // and if we are calling from cron, we send the task back
        // this will happen if crons runs while the student is still typing and after the transcript has finished processing
        $transcribestep = self::fetch_step_no($moduleinstance, constants::STEP_SELFTRANSCRIBE);
        if (empty($attempt->selftranscript) && $transcribestep !== false) {
            if ($trace) {
                $trace->output("Self Transcript not ready yet. quitting");
                return false;
            }
        }

        // If we do not have automatic transcripts, try to fetch them.
        $recordstep = self::fetch_step_no($moduleinstance, constants::M_STEP_RECORD);
        $hastranscripts = !empty($attempt->jsontranscript);
        // If we have no record step, this is a written assignment.
        if (!$hastranscripts && $recordstep === false) {
            // Fake some ai data so we dont need to rewrite the whole world.
            $DB->update_record(
                constants::M_ATTEMPTSTABLE,
                ['id' => $attempt->id, 'transcript' => $attempt->selftranscript, 'jsontranscript' => '{}']
            );
            // If we have a record step but no transcripts.
        } else if (!$hastranscripts) {
            $attemptwithtranscripts = self::retrieve_transcripts_from_s3($attempt);
            $hastranscripts = $attemptwithtranscripts !== false;

            // If we are calling from cron, just return here.
            if (!$hastranscripts && $trace) {
                $trace->output("Transcript not ready yet");
                return false;
            }

            // If we fetched the transcript, and this activity has no manual self transcript, use the auto transcript as manual.
            if ($transcribestep === false && $hastranscripts) {
                $attempt->selftranscript = $attemptwithtranscripts->transcript;
                $DB->update_record(constants::M_ATTEMPTSTABLE, ['id' => $attempt->id, 'selftranscript' => $attempt->selftranscript]);
            }
            $attempt = $DB->get_record(constants::M_ATTEMPTSTABLE, ['id' => $attempt->id]);
        }

        // This should run down the aitranscript constructor and do the diffs if the passage arrives late or on time, but not redo.
        // This line caused an error if the user entered a blank transcript. Do we need to check for empty?
        // if($hastranscripts && !empty($attempt->selftranscript)){
        // Speech recognised in the browser comes back with no punctuation at all, so add it before the statistics,
        // the grammar check and the AI grade read the transcript.
        if ($hastranscripts) {
            $attempt = self::punctuate_attempt_transcript($attempt, $moduleinstance, $contextid);
        }

        if ($hastranscripts) {
            $autotranscript = $attempt->transcript;
            $aitranscript = new \mod_solo\aitranscript(
                $attempt->id,
                $contextid,
                $attempt->selftranscript,
                $attempt->transcript,
                $attempt->jsontranscript
            );
            // $attempt = $attempthelper->fetch_latest_complete_attempt();
        }

        // get token, for web service calls
        $siteconfig = get_config(constants::M_COMPONENT);
        $token = self::fetch_token($siteconfig->apiuser, $siteconfig->apisecret);

        // get target words
        $targetwords = self::fetch_targetwords($attempt->topictargetwords);

        // for relevance, the default is to use the model answer embedding
        // but that's not helful with an open ended question e.g "what would you do with a million dollars?"
        // so we use the speaking topic
        $agoptions = json_decode($moduleinstance->autogradeoptions);
        $targettopic = false;
        if ($agoptions->relevancegrade == constants::RELEVANCE_QUESTION) {
            $targettopic = strip_tags($moduleinstance->speakingtopic);
        }

        // get text analyser
        $passage = $attempt->selftranscript;
        $userlanguage = false;
        $textanalyser = new textanalyser(
            $token,
            $passage,
            $moduleinstance->region,
            $moduleinstance->ttslanguage,
            $moduleinstance->modelttsembedding,
            $userlanguage,
            $targettopic,
            $contextid
        );

        // update statistics and grammar correction if we need to
        if ($hastranscripts) {
            // if we don't already have stats calculate them
            if (!$DB->get_records(constants::M_STATSTABLE, ['attemptid' => $attempt->id])) {

                $stats = $textanalyser->process_all_stats($targetwords);
                if ($stats) {
                    // for historical reasons some Solo stats field names are weird
                    // but text analyser returns nice names, here we turn them into weird ones.
                    $stats->turns = $stats->sentences;
                    unset($stats->sentences);
                    $stats->avturn = $stats->sentenceavg;
                    unset($stats->sentenceavg);
                    $stats->longestturn = $stats->sentencelongest;
                    unset($stats->sentencelongest);
                    $stats->uniquewords = $stats->wordsunique;
                    unset($stats->wordsunique);
                    $stats->longwords = $stats->wordslong;
                    unset($stats->wordslong);
                    // also calculate WPM
                    $duration = textanalyser::fetch_duration_from_transcript($attempt->jsontranscript);
                    // Browser speech recognition gives no word timings, so fall back to how long the recording was.
                    if (!$duration && !empty($attempt->rectime)) {
                        $duration = $attempt->rectime;
                    }
                    if ($stats->words && $duration) {
                        $stats->wpm = round(($stats->words / $duration) * 60, 0);
                    } else {
                        $stats->wpm = 0;
                    }

                    // then we save them
                    self::save_stats($stats, $attempt);
                }

                // recalculate AI data, if the selftranscription is altered AND we have a jsontranscript
                if ($attempt->jsontranscript) {
                    $aitranscript = new \mod_solo\aitranscript($attempt->id, $contextid, $passage, $attempt->transcript, $attempt->jsontranscript);
                    $aitranscript->recalculate($passage, $attempt->transcript, $attempt->jsontranscript);
                }
            }
        }

        //Feedback language for AI instructions
        $feedbacklanguage = self::fetch_feedback_language($moduleinstance, $attempt);

        // Do we need aI data
        $studentresponse = $attempt->selftranscript;
        $maxmarks = 100;
        $aigraderesults = false;
        // if we do not already have an ai grade, and we have all the info we need to fetch one, lets do it
        if ($attempt->aigrade == null && !empty($studentresponse) && !empty($moduleinstance->feedbackscheme) && !empty($moduleinstance->markscheme)) {
            $instructions = new \stdClass();
            $instructions->feedbackscheme = $moduleinstance->feedbackscheme;
            $instructions->feedbacklanguage = $feedbacklanguage;
            $instructions->markscheme = $moduleinstance->markscheme;
            $instructions->maxmarks = $maxmarks;
            $instructions->questiontext = strip_tags($moduleinstance->speakingtopic);
            $instructions->modeltext = '';
            // Fill in any placeholders ({topic}, {level}, ...) from the activity's settings.
            $instructions = self::prepare_ai_instructions($instructions, $moduleinstance, $moduleinstance->ttslanguage);
            $isspeech = !self::is_textonlysubmission($moduleinstance);
            $aigraderesults = self::fetch_ai_grade(
                $token,
                $moduleinstance->region,
                $moduleinstance->ttslanguage,
                $isspeech,
                $studentresponse,
                $instructions,
                $contextid
            );
            $attempt = self::store_ai_grade($attempt, $aigraderesults);
        }

        // Process grammar correction (it won't fetch again if it has it already)
        if ($aigraderesults && isset($aigraderesults->correctedtext)) {
            self::process_grammar_correction($moduleinstance, $attempt, $aigraderesults->correctedtext, $contextid);
        } else {
            self::process_grammar_correction($moduleinstance, $attempt, false, $contextid);
        }

        // if we have an ungraded activity, lets grade it
        if ($hastranscripts && $requiresgrading) {
            $stats = self::fetch_stats($attempt, $moduleinstance);
            self::autograde_attempt($attempt->id, $stats);
            $attempt = $DB->get_record(constants::M_ATTEMPTSTABLE, ['id' => $attempt->id]);
        }

        return $attempt;
    }


    /**
     * Does this transcript need punctuation adding?
     *
     * The browser's own speech recognition returns none at all, which leaves the whole answer as one sentence,
     * and makes the grammar check report every missing full stop as a mistake. The cloud recognisers punctuate as
     * they go, so their transcripts are left alone. Same test as the Poodll API uses.
     *
     * @param string $text
     * @return bool
     */
    public static function needs_punctuation($text)
    {
        if (trim((string) $text) === '') {
            return false;
        }
        $punctuation = '/[.,!?;:()\[\]{}"«»„“”‹›¡¿،؛؟。、「」『』【】《》]/u';
        if (preg_match($punctuation, $text)) {
            return false;
        }
        // The service caps its answer, so a long answer would come back cut short. Its words would then not match
        // and we would throw the result away, so do not ask in the first place.
        return str_word_count($text) <= self::PUNCTUATION_MAXWORDS;
    }

    /**
     * Are these the same words, ignoring punctuation and capitals?
     *
     * The service is told to add punctuation without changing any words. This checks that it did, so a wandering
     * answer can never rewrite what a student said.
     *
     * @param string $before
     * @param string $after
     * @return bool
     */
    public static function same_words($before, $after)
    {
        $normalise = function ($text) {
            $text = \core_text::strtolower($text);
            // Drop everything that is not a letter, a number or an apostrophe, so "beer," matches "beer".
            $text = preg_replace('/[^\p{L}\p{N}\']+/u', ' ', $text);
            return array_values(array_filter(explode(' ', trim($text)), function ($word) {
                return $word !== '';
            }));
        };
        return $normalise($before) === $normalise($after);
    }

    /**
     * Ask the Poodll API to punctuate a passage of speech.
     *
     * @param string $token The Cloud Poodll token.
     * @param string $region
     * @param string $language The activity language, eg en-US.
     * @param string $text
     * @param int|null $contextid The activity's context, for the Moodle AI action register.
     * @return string|false The punctuated text, or false if the service could not do it.
     */
    public static function fetch_punctuated_text($token, $region, $language, $text, $contextid = null)
    {
        if (aimanager::uses_moodle_ai()) {
            return (new aimanager($contextid, $language))->punctuate($text);
        }
        $params = [
            'wstoken' => $token,
            'wsfunction' => 'local_cpapi_call_ai',
            'moodlewsrestformat' => 'json',
            'action' => 'add_punctuation',
            'subject' => '',
            'prompt' => $text,
            'language' => $language,
            'appid' => constants::M_COMPONENT,
            'region' => $region,
            'owner' => hash('md5', $token),
        ];
        $response = self::curl_fetch(self::get_cloud_poodll_server() . '/webservice/rest/server.php', $params);
        if (!self::is_json($response)) {
            return false;
        }
        $payload = json_decode($response);
        if (!isset($payload->returnCode) || $payload->returnCode != 0 || !isset($payload->returnMessage)) {
            return false;
        }
        $punctuated = trim((string) $payload->returnMessage);
        return $punctuated === '' ? false : $punctuated;
    }

    /**
     * Add punctuation to an attempt's transcript, if it has none.
     *
     * Done before anything reads the transcript, so the statistics, the grammar check, the AI grade and the student
     * all see the same text. Once punctuated it is left alone, so processing an attempt again costs nothing.
     *
     * @param \stdClass $attempt
     * @param \stdClass $moduleinstance
     * @param int|null $contextid The activity's context, for the Moodle AI action register.
     * @return \stdClass The attempt, punctuated if it could be.
     */
    public static function punctuate_attempt_transcript($attempt, $moduleinstance, $contextid = null)
    {
        global $DB;

        if (!self::needs_punctuation($attempt->transcript)) {
            return $attempt;
        }
        // A Moodle AI provider needs no Cloud Poodll token.
        $token = '';
        if (!aimanager::uses_moodle_ai()) {
            $siteconfig = get_config(constants::M_COMPONENT);
            $token = self::fetch_token($siteconfig->apiuser, $siteconfig->apisecret);
            if (empty($token)) {
                return $attempt;
            }
        }
        $language = $moduleinstance->ttslanguage;
        $punctuated = self::fetch_punctuated_text(
            $token,
            $moduleinstance->region,
            $language,
            $attempt->transcript,
            $contextid
        );
        if ($punctuated === false) {
            return $attempt;
        }
        if (!self::same_words($attempt->transcript, $punctuated)) {
            // It changed the words, so it is not a punctuated copy of what the student said. Keep theirs.
            $message = 'mod_solo: punctuation changed the words of attempt ' . $attempt->id . ', keeping the original';
            debugging($message, DEBUG_DEVELOPER);
            return $attempt;
        }

        $update = ['id' => $attempt->id, 'transcript' => $punctuated];
        // The graded text too, where it is the transcript rather than something the student typed.
        if (trim((string) $attempt->selftranscript) === trim((string) $attempt->transcript)) {
            $update['selftranscript'] = $punctuated;
        }
        $DB->update_record(constants::M_ATTEMPTSTABLE, $update);
        foreach ($update as $field => $value) {
            $attempt->{$field} = $value;
        }
        return $attempt;
    }

    /**
     * Store the AI grade and feedback on an attempt, whichever of them came back.
     *
     * They are stored independently: an AI reply with marks but no feedback used to be thrown away whole, so the
     * mark never reached the attempt. The grade formula then treats the AI part as 100% (see autograde_attempt),
     * which quietly drops the AI assessment out of the grade.
     *
     * @param \stdClass $attempt The attempt.
     * @param \stdClass|false $aigraderesults What fetch_ai_grade() returned.
     * @return \stdClass The attempt, with anything stored set on it too.
     */
    public static function store_ai_grade($attempt, $aigraderesults)
    {
        global $DB;

        if (!$aigraderesults) {
            return $attempt;
        }
        $update = ['id' => $attempt->id];
        if (isset($aigraderesults->marks) && $aigraderesults->marks !== null && is_numeric($aigraderesults->marks)) {
            $update['aigrade'] = $aigraderesults->marks;
        }
        if (isset($aigraderesults->feedback) && $aigraderesults->feedback !== null) {
            // The feedback is stored as json, and the display side only shows it if it is valid json.
            $update['aifeedback'] = is_string($aigraderesults->feedback) && self::is_json($aigraderesults->feedback)
                ? $aigraderesults->feedback : json_encode($aigraderesults->feedback);
        }
        if (count($update) === 1) {
            return $attempt;
        }
        $DB->update_record(constants::M_ATTEMPTSTABLE, $update);
        foreach ($update as $field => $value) {
            $attempt->{$field} = $value;
        }
        return $attempt;
    }

    /**
     * Fetch and store the grammar correction for an attempt, if it has none yet.
     *
     * @param \stdClass $moduleinstance
     * @param \stdClass $attempt
     * @param string|false $corrections A correction already made (by the AI grade), or false to ask for one.
     * @param int|null $contextid The activity's context, for the Moodle AI action register.
     * @return string|false|null The grammar correction.
     */
    public static function process_grammar_correction($moduleinstance, $attempt, $corrections = false, $contextid = null)
    {
        global $DB;

        if (!empty($attempt->grammarcorrection)) {
            return $attempt->grammarcorrection;
        }

        // If this is English then lets see if we can get a grammar correction
        // if(!empty($attempt->selftranscript) && self::is_english($moduleinstance)){
        if (!empty($attempt->selftranscript)) {
            if (empty($attempt->grammarcorrection)) {
                $siteconfig = get_config(constants::M_COMPONENT);
                $token = self::fetch_token($siteconfig->apiuser, $siteconfig->apisecret);
                // get text analyser
                $textanalyser = new textanalyser(
                    $token,
                    $attempt->selftranscript,
                    $moduleinstance->region,
                    $moduleinstance->ttslanguage,
                    false,
                    false,
                    false,
                    $contextid
                );
                $gcdata = $textanalyser->process_grammar_correction($attempt->selftranscript, $corrections);
                $grammarcorrection = $gcdata['gcorrections'];
                $gcerrors = $gcdata['gcerrors'];
                $gcmatches = $gcdata['gcmatches'];
                $gcerrorcount = $gcdata['gcerrorcount'];

                if ($grammarcorrection) {
                    // set grammar correction (GC)
                    $attempt->grammarcorrection = $grammarcorrection;
                    $DB->update_record(
                        constants::M_ATTEMPTSTABLE,
                        [
                            'id' => $attempt->id,
                            'grammarcorrection' => $attempt->grammarcorrection
                        ]
                    );

                    if (self::is_json($gcerrors) && self::is_json($gcmatches)) {
                        $stats = $DB->get_record(constants::M_STATSTABLE, ['attemptid' => $attempt->id]);
                        if ($stats) {
                            $DB->update_record(
                                constants::M_STATSTABLE,
                                [
                                    'id' => $stats->id,
                                    'gcerrorcount' => $gcerrorcount,
                                    'gcerrors' => $gcerrors,
                                    'gcmatches' => $gcmatches
                                ]
                            );
                        }
                    }
                }
            }
        }
        return $attempt->grammarcorrection;
    }

    public static function fetch_grammar_correction_diff($selftranscript, $correction, $direction = 'l2r')
    {

        // turn the passage and transcript into an array of words
        $alternatives = diff::fetchAlternativesArray('');
        $wildcards = diff::fetchWildcardsArray($alternatives);

        // the direction of diff depends on which text we want to mark up. Because we only highlight
        // this is because if we show the pre-text (eg student typed text) we can not highlight corrections .. they are not there
        // if we show post-text (eg corrections) we can not highlight mistakes .. they are not there
        // the diffs tell us where the diffs are with relation to text A
        if ($direction == 'l2r') {
            $passagebits = diff::fetchWordArray($selftranscript);
            $transcriptbits = diff::fetchWordArray($correction);
        } else {
            $passagebits = diff::fetchWordArray($correction);
            $transcriptbits = diff::fetchWordArray($selftranscript);
        }

        // fetch sequences of transcript/passage matched words
        // then prepare an array of "differences"
        $passagecount = count($passagebits);
        $transcriptcount = count($transcriptbits);
        // rough estimate of insertions
        $insertioncount = $transcriptcount - $passagecount;
        if ($insertioncount < 0) {
            $insertioncount = 0;
        }

        $language = constants::M_LANG_ENUS;
        $sequences = diff::fetchSequences($passagebits, $transcriptbits, $alternatives, $language);

        // fetch diffs
        $diffs = diff::fetchDiffs($sequences, $passagecount, $transcriptcount);
        $diffs = diff::applyWildcards($diffs, $passagebits, $wildcards);

        // from the array of differences build error data, match data, markers, scores and metrics
        $errors = new \stdClass();
        $matches = new \stdClass();
        $currentword = 0;
        $lastunmodified = 0;
        // loop through diffs
        foreach ($diffs as $diff) {
            $currentword++;
            switch ($diff[0]) {
                case Diff::UNMATCHED:
                    // we collect error info so we can count and display them on passage
                    $error = new \stdClass();
                    $error->word = $passagebits[$currentword - 1];
                    $error->wordnumber = $currentword;
                    $errors->{$currentword} = $error;
                    break;

                case Diff::MATCHED:
                    // we collect match info so we can play audio from selected word
                    $match = new \stdClass();
                    $match->word = $passagebits[$currentword - 1];
                    $match->pposition = $currentword;
                    $match->tposition = $diff[1];
                    $match->audiostart = 0;// not meaningful when processing corrections
                    $match->audioend = 0;// not meaningful when processing corrections
                    $match->altmatch = $diff[2];// not meaningful when processing corrections
                    $matches->{$currentword} = $match;
                    $lastunmodified = $currentword;
                    break;

                default:
                // do nothing
                // should never get here

            }
        }
        $sessionendword = $lastunmodified;

        // discard errors that happen after session end word.
        $errorcount = 0;
        $finalerrors = new \stdClass();
        foreach ($errors as $key => $error) {
            if ($key < $sessionendword) {
                $finalerrors->{$key} = $error;
                $errorcount++;
            }
        }
        // finalise and serialise session errors
        $sessionerrors = json_encode($finalerrors);
        $sessionmatches = json_encode($matches);

        return [$sessionerrors, $sessionmatches, $insertioncount];

    }

    /*
     * TO DO -  remove this
     */

    // we leave it up to the grading logic how/if it adds the ai grades to gradebook
    public static function calc_grammarspell_stats($selftranscript, $region, $language, $stats)
    {
        // init stats with defaults
        $stats->autospell = "";
        $stats->autogrammar = "";
        $stats->autospellscore = 100;
        $stats->autogrammarscore = 100;
        $stats->autospellerrors = 0;
        $stats->autogrammarerrors = 0;

        // if we have no words for whatever reason the calc will not work
        if (!$stats->words || $stats->words < 1) {
            // update spelling and grammar stats in DB
            return $stats;
        }

        // get lanserver lang string
        switch ($language) {
            case constants::M_LANG_ARSA:
            case constants::M_LANG_ARAE:
                $uselanguage = 'ar';
                break;
            default:
                $uselanguage = $language;
        }

        // fetch grammar stats
        $lturl = self::fetch_lang_server_url($region, 'lt');
        $postdata = ['text' => $selftranscript, 'language' => $uselanguage];
        $autogrammar = self::curl_fetch($lturl, $postdata, 'post');
        // default grammar score
        $autogrammarscore = 100;

        // fetch spell stats
        $spellcheckurl = self::fetch_lang_server_url($region, 'spellcheck');
        $spelltranscript = diff::cleanText($selftranscript);
        $postdata = ['passage' => $spelltranscript, 'lang' => $uselanguage];
        $autospell = self::curl_fetch($spellcheckurl, $postdata, 'post');
        // default spell score
        $autospellscore = 100;

        // calc grammar score
        if (self::is_json($autogrammar)) {
            // work out grammar
            $grammarobj = json_decode($autogrammar);
            $incorrect = count($grammarobj->matches);
            $stats->autogrammarerrors = $incorrect;
            $raw = $stats->words - ($incorrect * 3);
            if ($raw < 1) {
                $autogrammarscore = 0;
            } else {
                $autogrammarscore = round($raw / $stats->words, 2) * 100;
            }

            $stats->autogrammar = $autogrammar;
            $stats->autogrammarscore = $autogrammarscore;
        }

        // calculate spell score
        if (self::is_json($autospell)) {

            // work out spelling
            $spellobj = json_decode($autospell);
            $correct = 0;
            if ($spellobj->status) {
                $spellarray = $spellobj->data->results;
                foreach ($spellarray as $val) {
                    if ($val) {
                        $correct++;
                    } else {
                        $stats->autospellerrors++;
                    }
                }

                if ($correct > 0) {
                    $autospellscore = round($correct / $stats->words, 2) * 100;
                } else {
                    $autospellscore = 0;
                }
            }
        }

        // update spelling and grammar stats in data object and return
        $stats->autospell = $autospell;
        $stats->autogrammar = $autogrammar;
        $stats->autospellscore = $autospellscore;
        $stats->autogrammarscore = $autogrammarscore;
        return $stats;
    }


    // fetch stats, one way or the other
    public static function fetch_stats($attempt, $moduleinstance = false)
    {
        global $DB;
        // if we have stats in the database, lets use those
        $stats = $DB->get_record(constants::M_STATSTABLE, ['attemptid' => $attempt->id]);

        // target words ratio - for visual chart
        if ($stats) {
            if ($stats->totaltargetwords > 0) {
                $stats->targetwordsratio = round($stats->targetwords / $stats->totaltargetwords, 2) * 100;
            } else {
                $stats->targetwordsratio = 0;
            }
        }

        // AI inaccuracy -  for visual chart
        if ($stats) {
            $stats->aiinaccuracy = 100 - $stats->aiaccuracy;
        }

        // 0 aiaccuracy means absolutely nothing was matched
        // -1 means we do not have ai data
        if ($stats && $stats->aiaccuracy < 0) {
            $stats->aiaccuracy = '--';
        }

        //CEFR Mapping
        if ($stats && isset($stats->cefrlevel) && $moduleinstance) {
            $isenglish = self::is_english($moduleinstance->ttslanguage);
            switch (strtoupper($stats->cefrlevel)) {
                case 'A1':
                    if ($isenglish && $moduleinstance->showieltslevel) {
                        $stats->ieltslevel = '0 - 3.5';
                    }
                    if ($isenglish && $moduleinstance->showtoefllevel) {
                        $stats->toefllevel = '0 - 30';
                    }
                    if ($moduleinstance->showgenericlevel) {
                        $stats->genericlevel = get_string('beginner', constants::M_COMPONENT);
                    }
                    break;
                case 'A2':
                    if ($isenglish && $moduleinstance->showieltslevel) {
                        $stats->ieltslevel = '4 - 4.5';
                    }
                    if ($isenglish && $moduleinstance->showtoefllevel) {
                        $stats->toefllevel = '31 - 59';
                    }
                    if ($moduleinstance->showgenericlevel) {
                        $stats->genericlevel = get_string('intermediate', constants::M_COMPONENT);
                    }
                    break;
                case 'B1':
                    if ($isenglish && $moduleinstance->showieltslevel) {
                        $stats->ieltslevel = '5 - 5.5';
                    }
                    if ($isenglish && $moduleinstance->showtoefllevel) {
                        $stats->toefllevel = '60 - 78';
                    }
                    if ($moduleinstance->showgenericlevel) {
                        $stats->genericlevel = get_string('highintermediate', constants::M_COMPONENT);
                    }
                    break;
                case 'B2':
                    if ($isenglish && $moduleinstance->showieltslevel) {
                        $stats->ieltslevel = '6 - 6.5';
                    }
                    if ($isenglish && $moduleinstance->showtoefllevel) {
                        $stats->toefllevel = '79 - 93';
                    }
                    if ($moduleinstance->showgenericlevel) {
                        $stats->genericlevel = get_string('lowadvanced', constants::M_COMPONENT);
                    }
                    break;
                case 'C1':
                    if ($isenglish && $moduleinstance->showieltslevel) {
                        $stats->ieltslevel = '7 - 7.5';
                    }
                    if ($isenglish && $moduleinstance->showtoefllevel) {
                        $stats->toefllevel = '94 - 114';
                    }
                    if ($moduleinstance->showgenericlevel) {
                        $stats->genericlevel = get_string('advanced', constants::M_COMPONENT);
                    }
                    break;
                case 'C2':
                    if ($isenglish && $moduleinstance->showieltslevel) {
                        $stats->ieltslevel = '8 - 9';
                    }
                    if ($isenglish && $moduleinstance->showtoefllevel) {
                        $stats->toefllevel = '115 - 120';
                    }
                    if ($moduleinstance->showgenericlevel) {
                        $stats->genericlevel = get_string('upperadvanced', constants::M_COMPONENT);
                    }
                    break;
                default:
                    $stats->cefrlevel = '';
            }
            if (!$moduleinstance->showcefrlevel) {
                unset($stats->cefrlevel);
            }
        }//end of cefr mapping


        return $stats;
    }

    // save / update stats
    public static function save_stats($stats, $attempt)
    {
        global $DB;
        $stats->solo = $attempt->solo;
        $stats->attemptid = $attempt->id;
        $stats->userid = $attempt->userid;
        $stats->timemodified = time();

        $oldstats = $DB->get_record(constants::M_STATSTABLE, ['attemptid' => $attempt->id]);
        if ($oldstats) {
            $stats->id = $oldstats->id;
            $DB->update_record(constants::M_STATSTABLE, $stats);
        } else {
            $stats->timecreated = time();
            $stats->createdby = $attempt->userid;
            $DB->insert_record(constants::M_STATSTABLE, $stats);
        }
        return;
    }

    /*
     * TO DO -  remove this
     */
    // calculate stats of transcript (no db code)
    public static function calculate_stats($usetranscript, $attempt, $language)
    {
        $stats = new \stdClass();
        $stats->turns = 0;
        $stats->words = 0;
        $stats->avturn = 0;
        $stats->longestturn = 0;
        $stats->targetwords = 0;
        $stats->totaltargetwords = 0;
        $stats->aiaccuracy = -1;

        if (!$usetranscript || empty($usetranscript)) {
            return $stats;
        }

        $items = preg_split('/[!?.]+(?![0-9])/', $usetranscript);
        $transcriptarray = array_filter($items);
        $totalturnlengths = 0;
        $jsontranscript = '';

        foreach ($transcriptarray as $sentence) {
            // wordcount will be different for different languages
            $wordcount = self::mb_count_words($sentence, $language);

            if ($wordcount === 0) {
                continue;
            }
            $jsontranscript .= $sentence . ' ';
            $stats->turns++;
            $stats->words += $wordcount;
            $totalturnlengths += $wordcount;
            if ($stats->longestturn < $wordcount) {
                $stats->longestturn = $wordcount;
            }
        }
        if (!$stats->turns) {
            return false;
        }
        $stats->avturn = round($totalturnlengths / $stats->turns);
        $targetwords = self::fetch_targetwords($attempt->topictargetwords);
        $stats->totaltargetwords = count($targetwords);

        $searchpassage = strtolower($jsontranscript);
        foreach ($targetwords as $theword) {
            $searchword = self::cleanText($theword);
            if (empty($searchword) || empty($searchpassage)) {
                $usecount = 0;
            } else {
                $usecount = substr_count($searchpassage, $searchword);
            }
            if ($usecount) {
                $stats->targetwords++;
            }
        }
        return $stats;
    }


    // clear AI data
    // we might do this if the user re-records
    public static function update_stat_aiaccuracy($attemptid, $accuracy)
    {
        global $DB;

        $stats = $DB->get_record(constants::M_STATSTABLE, ['attemptid' => $attemptid]);
        if ($stats) {
            if ($stats->aiaccuracy !== $accuracy) {
                $stats->aiaccuracy = $accuracy;
                $DB->update_record(constants::M_STATSTABLE, $stats);

                // update grades in this case
                self::autograde_attempt($attemptid, $stats);

            }
        }
    }

    public static function autograde_attempt($attemptid, $stats = false)
    {
        global $DB;

        $attempt = $DB->get_record(constants::M_ATTEMPTSTABLE, ['id' => $attemptid]);
        // if no attempt can be found, all is lost.
        if (!$attempt) {
            return;
        }
        // if this was human graded do not mess with it
        if ($attempt->manualgraded) {
            return;
        }
        // we will need our module instance too
        $moduleinstance = $DB->get_record(constants::M_TABLE, ['id' => $attempt->solo]);
        if (!$moduleinstance) {
            return;
        }
        // if autograding we should not be here
        if (!$moduleinstance->enableautograde) {
            return;
        }

        // if its already been autograded ... why are we doing it again?
        // it can also be called from utils::update_stat_aiaccuracy
        // TO DO - prevent that happening
        /*
        if($attempt->autogradelog !== null && self::is_json($attempt->autogradelog)){
            return;
        }
        */

        // We might need AI table data too.
        $airesult = $DB->get_record(constants::M_AITABLE, ['attemptid' => $attemptid]);

        // Figure out the autograde.
        $agoptions = json_decode($moduleinstance->autogradeoptions);

        // Autograde log.
        $aglog = [];

        // basescore
        $basescore = $agoptions->gradebasescore;

        // Wordcount value.
        $thewordcount = $agoptions->gradewordcount == 'totalunique' ? $stats->uniquewords : $stats->words;
        $gradewordgoal = $moduleinstance->gradewordgoal;
        if ($gradewordgoal < 1) {
            $gradewordgoal = 1;
        }//what kind of person would set to 0 anyway?
        $wordratio = round(($thewordcount / $gradewordgoal), 2);
        if ($wordratio > 1) {
            $wordratio = 1;
        }
        $aglog[] = "Words% = Total words($agoptions->gradewordcount)/ Words goal";
        $aglog[] = "Words% = $thewordcount / $gradewordgoal = " . (100 * $wordratio) . "%";

        // Ratio to apply to start ratio.
        switch ($agoptions->graderatioitem) {
            case 'accuracy':
                if ($airesult) {
                    $accuracyratio = $stats->aiaccuracy;
                }
                break;
            case '--':
            default:
                $accuracyratio = 100;
                $aglog[] = "Accuracy%: is not considered. Defaulting to 100%";
                break;

        }
        $aglog[] = "Accuracy% = % AI transcript matches manual transcript";
        if (!is_number($accuracyratio) && !is_numeric($accuracyratio)) {
            $accuracyratio = 100;
            $aglog[] = "Accuracy%: is not considered. Defaulting to 100%";
        }

        $aglog[] = "Accuracy% = " . $accuracyratio . "%";
        $accuracyratio = $accuracyratio * .01;

        // Ratio for relevance
        $relevanceratio = 1;
        if (isset($agoptions->relevancegrade)) {

            switch ($agoptions->relevancegrade) {
                case constants::RELEVANCE_QUESTION:
                    $margin = 10;
                    $aglog[] = "Relevance% = % Submission is on topic. Margin of $margin%";
                    // we assume a relevance of 80% (given the vagaries of AI) is a good answer,
                    $calculatedrelevance = round($stats->relevance / 100, 2);
                    $relevanceratio = round(min($stats->relevance + $margin, 100) / 100, 2);
                    $aglog[] = "Relevance% = (" . (100 * $calculatedrelevance) . " + $margin )% => " . (100 * $relevanceratio) . "%";
                    break;

                case constants::RELEVANCE_MODEL:
                    $margin = 10;
                    $aglog[] = "Relevance% = % Submission is similar to model answer. Margin of $margin%";
                    // we assume a relevance of 85% (given the vagaries of AI) is a good answer,
                    $calculatedrelevance = round($stats->relevance / 100, 2);
                    $relevanceratio = round(min($stats->relevance + $margin, 100) / 100, 2);
                    $aglog[] = "Relevance% = (" . (100 * $calculatedrelevance) . " + $margin )% => " . (100 * $relevanceratio) . "%";
                    break;

                default:
                    $aglog[] = "Relevance%: is not considered. Defaulting to 100%";
                    $aglog[] = "Relevance% = 100%";
                    $relevanceratio = 1;
            }
        }

        // AI Grade
        if (isset($agoptions->aigradeitem) && $agoptions->aigradeitem == constants::AIGRADE_USE && $attempt->aigrade !== null) {
            // Log the guideline as the AI was given it, with its placeholders filled in.
            $loginstructions = (object) [
                'markscheme' => $moduleinstance->markscheme,
                'feedbacklanguage' => self::fetch_feedback_language($moduleinstance, $attempt),
            ];
            $markscheme = self::prepare_ai_instructions(
                $loginstructions,
                $moduleinstance,
                $moduleinstance->ttslanguage
            )->markscheme;
            $aglog[] = "AI Grade% = is calculated from the following guideline: \"$markscheme\"";
            $aglog[] = "AI Grade% = is $attempt->aigrade%";
            $aigraderatio = $attempt->aigrade * .01;
        } else {
            $aglog[] = "AI Grade%: is not used. Defaulting to 100%";
            $aglog[] = "AI Grade% = 100%";
            $aigraderatio = 1;
        }

        // Begin with wordratio
        $autograde = $wordratio;

        // apply basescore (default 100%)
        // eg word score = 80% and base score = 80%
        // .80 x 80 = 64
        $autograde = $autograde * $basescore;

        // apply use ratio (default aiaccuracy / speaking clarity same thing)
        // eg we reduce score according to accuracy. in this case 50%
        // 64 x 50 x .01 = 32
        $autograde = $autograde * $accuracyratio;

        // apply ai grade ratio
        $autograde = $autograde * $aigraderatio;

        // apply relevance ratio
        $autograde = $autograde * $relevanceratio;

        // apply bonuses
        $bonustotal = 0;
        for ($bonusno = 1; $bonusno <= 4; $bonusno++) {
            switch ($agoptions->{'bonus' . $bonusno}) {

                case 'bigword':
                    $bonusscore = $stats->longwords;
                    break;
                case 'targetwordspoken':
                    $bonusscore = $stats->targetwords;
                    break;
                case 'sentence':
                    $bonusscore = $stats->turns;
                    break;
                case 'ideacount':
                    $bonusscore = $stats->ideacount;
                    break;
                case '--':
                default:
                    $bonusscore = 0;
                    break;

            }
            if ($bonusscore > 0) {
                $aglog[] = "Bonuses for " . $agoptions->{'bonus' . $bonusno} . ": +" . ($bonusscore * $agoptions->{'bonuspoints' . $bonusno});
            }
            $bonustotal += $agoptions->{'bonuspoints' . $bonusno} * $bonusscore;
            $autograde += $agoptions->{'bonuspoints' . $bonusno} * $bonusscore;
        }

        // Sanitize result.
        $autograde = round($autograde, 0);
        if ($autograde > 100) {
            $autograde = 100;
        } else if ($autograde < 0) {
            $autograde = 0;
        }

        // Update attempts table.
        $attempt->grade = round($autograde, 0);
        $aglog[] = "Autograde = Base score[$basescore] *"
            . " (Words[$wordratio] * Accuracy[$accuracyratio] * Relevance[$relevanceratio] * AI Grade[$aigraderatio])"
            . "  + bonustotal[$bonustotal] => $attempt->grade%";
        $attempt->autogradelog = json_encode($aglog);
        $DB->update_record(constants::M_ATTEMPTSTABLE, $attempt);

        // Update gradebook.
        $grade = new \stdClass();
        $grade->userid = $attempt->userid;
        $grade->rawgrade = $autograde;
        \solo_grade_item_update($moduleinstance, $grade);

        // fire an event to tell the world this happened
        $cm = \get_coursemodule_from_instance(constants::M_MODNAME, $moduleinstance->id);
        $context = \context_module::instance($cm->id);
        $event = \mod_solo\event\attempt_autograded::create_from_attempt($attempt, $context);
        $event->trigger();
    }

    // remove stats
    public static function remove_stats($attempt)
    {
        global $DB;

        $oldstats = $DB->get_record(constants::M_STATSTABLE, ['attemptid' => $attempt->id]);
        if ($oldstats) {
            $DB->delete_records(constants::M_STATSTABLE, ['id' => $oldstats->id]);
        }
    }

    // clear AI data
    // we might do this if the user re-records
    public static function clear_ai_data($activityid, $attemptid)
    {
        global $DB;
        $record = new \stdClass();
        $record->id = $attemptid;
        $record->transcript = '';
        $record->jsontranscript = '';
        $record->vtttranscript = '';

        // Remove AI data from attempts table
        $DB->update_record(constants::M_ATTEMPTSTABLE, $record);

        // update stats table
        self::update_stat_aiaccuracy($attemptid, -1);

        // Delete AI record
        $DB->delete_records(constants::M_AITABLE, ['attemptid' => $attemptid, 'moduleid' => $activityid]);
    }

    // register an adhoc task to pick up transcripts
    public static function register_aws_task($activityid, $attemptid, $modulecontextid, $cmid)
    {
        $s3task = new \mod_solo\task\solo_s3_adhoc();
        $s3task->set_component('mod_solo');

        $customdata = new \stdClass();
        $customdata->activityid = $activityid;
        $customdata->cmid = $cmid;
        $customdata->attemptid = $attemptid;
        $customdata->modulecontextid = $modulecontextid;
        $customdata->taskcreationtime = time();

        $s3task->set_custom_data($customdata);
        // queue it
        \core\task\manager::queue_adhoc_task($s3task);
        return true;
    }

    //get the correct feedback language from instance settings or user prefs
    public static function fetch_feedback_language($moduleinstance, $attempt)
    {
        $siteconfig = get_config(constants::M_COMPONENT);
        // The native language the student chose in Poodll WordCards or Poodll MiniLesson overrides the activity's.
        $feedbacklanguage = $moduleinstance->feedbacklanguage;
        if ($siteconfig->setnativelanguage) {
            $nativelanguage = get_user_preferences(constants::NATIVELANG_PREF, null, $attempt->userid);
            if (!empty($nativelanguage)) {
                // The preference is a locale code. Poodll AI expects one too, and a locale code passes through unchanged.
                $feedbacklanguage = self::lang_to_locale($nativelanguage);
            }
        }
        return $feedbacklanguage;
    }

    //Is the Language right to left ?
    public static function is_rtl($language)
    {
        switch ($language) {
            case constants::M_LANG_ARAE:
            case constants::M_LANG_ARSA:
            case constants::M_LANG_FAIR:
            case constants::M_LANG_HEIL:
                return true;
            default:
                return false;
        }
    }


    /*
     * Clean word of things that might prevent a match
     * i) lowercase it
     * ii) remove html characters
     * iii) replace any line ends with spaces (so we can "split" later)
     * iv) remove punctuation
     *
     */
    public static function cleantext($thetext)
    {
        // lowercaseify
        $thetext = strtolower($thetext);

        // remove any html
        $thetext = strip_tags($thetext);

        // replace all line ends with empty strings
        $thetext = preg_replace('#\R+#', '', $thetext);

        // remove punctuation
        // see https://stackoverflow.com/questions/5233734/how-to-strip-punctuation-in-php
        // $thetext = preg_replace("#[[:punct:]]#", "", $thetext);
        // https://stackoverflow.com/questions/5689918/php-strip-punctuation
        $thetext = preg_replace("/[[:punct:]]+/", "", $thetext);

        // remove bad chars
        $bopen = "“";
        $bclose = "”";
        $bsopen = '‘';
        $bsclose = '’';
        $bads = [$bopen, $bclose, $bsopen, $bsclose];
        foreach ($bads as $bad) {
            $thetext = str_replace($bad, '', $thetext);
        }

        // remove double spaces
        // split on spaces into words
        $textbits = explode(' ', $thetext);
        // remove any empty elements
        $textbits = array_filter($textbits, function ($value) {
            return $value !== '';
        });
        $thetext = implode(' ', $textbits);
        return $thetext;
    }

    // we use curl to fetch transcripts from AWS and Tokens from cloudpoodll
    // this is our helper
    public static function curl_fetch($url, $postdata = false, $method = 'get')
    {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');
        $curl = new \curl();

        if ($method == 'post') {
            $result = $curl->post($url, $postdata);
        } else {
            $result = $curl->get($url, $postdata);
        }
        return $result;
    }

    // This is called from the settings page and we do not want to make calls out to cloud.poodll.com on settings
    // page load, for performance and stability issues. So if the cache is empty and/or no token, we just show a
    // "refresh token" links
    public static function fetch_token_for_display($apiuser, $apisecret)
    {
        global $CFG;

        // First check that we have an API id and secret
        // refresh token
        $refresh = \html_writer::link(
            $CFG->wwwroot . constants::M_URL . '/refreshtoken.php',
            get_string('refreshtoken', constants::M_COMPONENT)
        ) . '<br>';

        $message = '';
        $apiuser = self::super_trim($apiuser);
        $apisecret = self::super_trim($apisecret);
        if (empty($apiuser)) {
            $message .= get_string('noapiuser', constants::M_COMPONENT) . '<br>';
        }
        if (empty($apisecret)) {
            $message .= get_string('noapisecret', constants::M_COMPONENT);
        }

        if (!empty($message)) {
            return $refresh . $message;
        }

        // Fetch from cache and process the results and display
        $cache = \cache::make_from_params(\cache_store::MODE_APPLICATION, constants::M_COMPONENT, 'token');
        $tokenobject = $cache->get('recentpoodlltoken');

        // if we have no token object the creds were wrong ... or something
        if (!($tokenobject)) {
            $message = get_string('notokenincache', constants::M_COMPONENT);
            // if we have an object but its no good, creds werer wrong ..or something
        } else if (!property_exists($tokenobject, 'token') || empty($tokenobject->token)) {
            $message = get_string('credentialsinvalid', constants::M_COMPONENT);
            // if we do not have subs, then we are on a very old token or something is wrong, just get out of here.
        } else if (!property_exists($tokenobject, 'subs')) {
            $message = 'No subscriptions found at all';
        }
        if (!empty($message)) {
            return $refresh . $message;
        }

        // we have enough info to display a report. Lets go.
        foreach ($tokenobject->subs as $sub) {
            $sub->expiredate = date('d/m/Y', $sub->expiredate);
            $message .= get_string('displaysubs', constants::M_COMPONENT, $sub) . '<br>';
        }
        // Is app authorised
        if (in_array(constants::M_COMPONENT, $tokenobject->apps)) {
            $message .= get_string('appauthorised', constants::M_COMPONENT) . '<br>';
        } else {
            $message .= get_string('appnotauthorised', constants::M_COMPONENT) . '<br>';
        }

        return $refresh . $message;

    }

    /**
     * Fetch a token for streaming speech recognition in the browser.
     *
     * A site's own Azure key is used when one is configured, otherwise an AssemblyAI token is fetched through
     * Cloud Poodll. Tokens are cached for the whole site, which is safe: one token can open many sessions.
     *
     * @param string $poodllregion The Poodll region of the activity.
     * @return \stdClass|false The token object (token, tokentype, region, validuntil, validseconds), or false.
     */
    public static function fetch_streaming_token($poodllregion)
    {
        $token = self::fetch_azure_token();
        if ($token) {
            return $token;
        }
        $tokentype = 'assemblyai';

        // If we already have a token with a useful life left, just use that. A token about to expire would make the
        // page refresh it almost at once, and again when the refresh hands back the same cached token, and every
        // refresh costs the recording the end of the sentence being spoken.
        $now = time();
        $cache = \cache::make_from_params(\cache_store::MODE_APPLICATION, constants::M_COMPONENT, 'token');
        $tokenobject = $cache->get($tokentype . 'token' . '_' . $poodllregion);
        if ($tokenobject && isset($tokenobject->validuntil) && $tokenobject->validuntil > $now + self::STREAMING_TOKEN_MINLIFE) {
            // For js we set the valid number of seconds.
            $tokenobject->validseconds = $tokenobject->validuntil - $now;
            return $tokenobject;
        }

        $conf = get_config(constants::M_COMPONENT);
        if (empty($conf->apiuser) || empty($conf->apisecret)) {
            return false;
        }
        $cloudpoodlltoken = self::fetch_token($conf->apiuser, $conf->apisecret);
        if (empty($cloudpoodlltoken)) {
            return false;
        }

        $params = [
            'wstoken' => $cloudpoodlltoken,
            'wsfunction' => 'local_cpapi_fetch_some_token',
            'moodlewsrestformat' => 'json',
            'region' => $poodllregion,
            'tokentype' => $tokentype,
        ];
        $serverurl = self::get_cloud_poodll_server() . '/webservice/rest/server.php';
        $response = self::curl_fetch($serverurl, $params);
        if (!self::is_json($response)) {
            return false;
        }
        $payloadobject = json_decode($response);
        if (!isset($payloadobject->returnCode) || $payloadobject->returnCode != 0 || !isset($payloadobject->returnMessage)) {
            return false;
        }

        $tokenobject = new \stdClass();
        $tokenobject->tokentype = $tokentype;
        $tokenobject->token = $payloadobject->returnMessage;
        $tokenobject->region = $poodllregion;
        $tokenobject->validuntil = $now + (10 * MINSECS);
        $cache->set($tokentype . 'token' . '_' . $poodllregion, $tokenobject);
        // For js we set the valid number of seconds.
        $tokenobject->validseconds = $tokenobject->validuntil - $now;
        return $tokenobject;
    }

    /**
     * Fetch an Azure speech token, using the site's own Azure key if one is configured.
     *
     * @return \stdClass|false The token object, or false if there is no key or the request failed.
     */
    public static function fetch_azure_token()
    {
        global $CFG;
        $conf = get_config(constants::M_COMPONENT);
        $apikey = isset($conf->azureapikey) ? $conf->azureapikey : '';
        $apiregion = isset($conf->azureapiregion) ? $conf->azureapiregion : '';
        if (empty($apikey) || empty($apiregion)) {
            return false;
        }

        // If we already have a token with a useful life left, just use that. See fetch_streaming_token().
        $now = time();
        $cache = \cache::make_from_params(\cache_store::MODE_APPLICATION, constants::M_COMPONENT, 'token');
        $tokenobject = $cache->get('azuretoken' . '_' . $apiregion);
        if ($tokenobject && isset($tokenobject->validuntil) && $tokenobject->validuntil > $now + self::STREAMING_TOKEN_MINLIFE) {
            // For js we set the valid number of seconds.
            $tokenobject->validseconds = $tokenobject->validuntil - $now;
            return $tokenobject;
        }

        $apidomain = 'microsoft.com';
        if (strpos($apiregion, 'china') === 0) {
            $apidomain = 'azure.cn';
        } else if (strpos($apiregion, 'usgov') === 0) {
            $apidomain = 'azure.us';
        }
        $fetchurl = 'https://' . $apiregion . '.api.cognitive.' . $apidomain . '/sts/v1.0/issueToken';
        require_once($CFG->libdir . '/filelib.php');
        $c = new \curl();
        $options = [
            'CURLOPT_HTTPHEADER' => [
                'Ocp-Apim-Subscription-Key: ' . $apikey,
                'Content-Length: 0',
            ],
            'CURLOPT_POSTFIELDS' => '',
            'CURLOPT_POST' => true,
        ];
        $response = $c->post($fetchurl, '', $options);
        if (!$response) {
            return false;
        }

        $tokenobject = new \stdClass();
        $tokenobject->token = $response;
        $tokenobject->tokentype = 'azure';
        $tokenobject->region = $apiregion;
        // Azure tokens are valid for 10 minutes, we refresh a minute early.
        $tokenobject->validuntil = $now + (9 * MINSECS);
        $cache->set('azuretoken' . '_' . $apiregion, $tokenobject);
        // For js we set the valid number of seconds.
        $tokenobject->validseconds = $tokenobject->validuntil - $now;
        return $tokenobject;
    }

    /**
     * The Azure speech regions, for the admin setting.
     *
     * @return array region code => name
     */
    public static function fetch_regions_azure()
    {
        return [
            'australiacentral' => 'Australia Central',
            'australiaeast' => 'Australia East',
            'australiasoutheast' => 'Australia Southeast',
            'brazilsouth' => 'Brazil South',
            'brazilsoutheast' => 'Brazil Southeast',
            'canadacentral' => 'Canada Central',
            'canadaeast' => 'Canada East',
            'centralindia' => 'Central India',
            'centralus' => 'Central US',
            'chinaeast' => 'China East',
            'chinaeast2' => 'China East 2',
            'chinaeast3' => 'China East 3',
            'chinanorth' => 'China North',
            'chinanorth2' => 'China North 2',
            'chinanorth3' => 'China North 3',
            'eastasia' => 'East Asia',
            'eastus' => 'East US',
            'eastus2' => 'East US 2',
            'francecentral' => 'France Central',
            'germanywestcentral' => 'Germany West Central',
            'israelcentral' => 'Israel Central',
            'italynorth' => 'Italy North',
            'japaneast' => 'Japan East',
            'japanwest' => 'Japan West',
            'koreacentral' => 'Korea Central',
            'mexicocentral' => 'Mexico Central',
            'newzealandnorth' => 'New Zealand North',
            'northcentralus' => 'North Central US',
            'northeurope' => 'North Europe',
            'polandcentral' => 'Poland Central',
            'qatarcentral' => 'Qatar Central',
            'southafricanorth' => 'South Africa North',
            'southcentralus' => 'South Central US',
            'southeastasia' => 'Southeast Asia',
            'southindia' => 'South India',
            'spaincentral' => 'Spain Central',
            'swedencentral' => 'Sweden Central',
            'switzerlandnorth' => 'Switzerland North',
            'uaenorth' => 'UAE North',
            'uksouth' => 'UK South',
            'ukwest' => 'UK West',
            'westcentralus' => 'West Central US',
            'westeurope' => 'West Europe',
            'westus2' => 'West US 2',
            'westus3' => 'West US 3',
        ];
    }

    /**
     * Template data for the in page streaming recorder (templates/streamrecorder.mustache).
     *
     * It saves the media (teachers grade against it), forces streaming (browser speech recognition has no word
     * timings and cannot record audio on Android), and has the cloud transcribe the saved audio as well, so an
     * attempt whose streaming transcript failed can still be graded from the server side transcript.
     *
     * @param \stdClass $cm The course module.
     * @param \stdClass $moduleinstance The solo instance.
     * @param string $cloudpoodlltoken The Cloud Poodll token, used for the media upload.
     * @return array|false The template data, or false if no streaming token can be had.
     */
    public static function fetch_streaming_recorder_data($cm, $moduleinstance, $cloudpoodlltoken)
    {
        global $CFG, $USER;

        // A token is only issued for a language the cloud recogniser can read. Without one the page falls back to
        // the browser's own speech recognition, or to the iframe recorder if the browser has none: the cloud
        // recogniser does not fail on a language it cannot read, it just returns nothing.
        $tokenobject = self::fetch_streaming_token($moduleinstance->region);
        if ($tokenobject && !self::streaming_supports_language($tokenobject->tokentype, $moduleinstance->ttslanguage)) {
            $tokenobject = false;
        }
        $cloudonly = (int) $moduleinstance->streamingrecord === constants::STREAMINGRECORD_CLOUDONLY;
        // Cloud only with no usable token means there is nothing for the in page recorder to do.
        if ($cloudonly && !$tokenobject) {
            return false;
        }
        // Minutes in the settings, 0 means no limit, and the timer treats 0 the same way.
        $maxtime = $moduleinstance->maxconvlength > 0 ? $moduleinstance->maxconvlength * 60 : 0;

        $uniqueid = \html_writer::random_id('solo_ttrec');
        return [
            'uniqueid' => $uniqueid,
            'cmid' => $cm->id,
            'language' => $moduleinstance->ttslanguage,
            'region' => $moduleinstance->region,
            'waveheight' => 75,
            'maxtime' => $maxtime,
            'hastimelimit' => $maxtime > 0,
            'asrurl' => self::fetch_lang_server_url($moduleinstance->region, 'transcribe'),
            'speechtoken' => $tokenobject ? $tokenobject->token : '',
            'speechtokenregion' => $tokenobject ? $tokenobject->region : '',
            'speechtokenvalidseconds' => $tokenobject ? $tokenobject->validseconds : 0,
            'speechtokentype' => $tokenobject ? $tokenobject->tokentype : '',
            // Only "cloud recogniser only" stops ttrecorder choosing the browser's own speech recognition.
            'forcestreaming' => $cloudonly ? 1 : 0,
            'hastoken' => $tokenobject ? 1 : 0,
            'savemedia' => 1,
            'savemediaregion' => $moduleinstance->region,
            'cloudpoodlltoken' => $cloudpoodlltoken,
            'wwwroot' => $CFG->wwwroot,
            'appid' => constants::M_COMPONENT,
            'owner' => hash('md5', $USER->username),
            'transcode' => 1,
            'transcribemedia' => 1,
            'expiredays' => $moduleinstance->expiredays,
            'mediatype' => 'audio',
            'cloudpoodllurl' => self::get_cloud_poodll_server(),
            // The counter before recording starts, in the same hh:mm:ss form timer.js uses.
            'initialtime' => sprintf('%02d:%02d:%02d', intdiv($maxtime, 3600), intdiv($maxtime % 3600, 60), $maxtime % 60),
            // For the playback player partial (mediasubmissionplayer), pointed at the recording once there is one.
            'UNIQID' => $uniqueid . '_player',
            'isaudiosubmission' => true,
            'audiofilename' => '',
        ];
    }

    /**
     * The options for the record step's recorder setting.
     *
     * @return array
     */
    public static function fetch_options_streamingrecord()
    {
        return [
            constants::STREAMINGRECORD_OFF => get_string('streamingrecord_off', constants::M_COMPONENT),
            constants::STREAMINGRECORD_PREFERBROWSER => get_string('streamingrecord_preferbrowser', constants::M_COMPONENT),
            constants::STREAMINGRECORD_CLOUDONLY => get_string('streamingrecord_cloudonly', constants::M_COMPONENT),
        ];
    }

    /**
     * The streaming speech provider this site uses: its own Azure key if one is set, otherwise AssemblyAI.
     *
     * @return string 'azure' or 'assemblyai'
     */
    public static function streaming_token_type()
    {
        $conf = get_config(constants::M_COMPONENT);
        return (!empty($conf->azureapikey) && !empty($conf->azureapiregion)) ? 'azure' : 'assemblyai';
    }

    /**
     * Whether this activity records with the in page streaming recorder rather than the Cloud Poodll iframe.
     *
     * The single decision point, for the record step and for the submit path. It looks at settings only and makes
     * no network calls, so the record step still falls back to the iframe if no streaming token can be fetched
     * (see fetch_streaming_recorder_data).
     *
     * @param \stdClass $moduleinstance The solo instance.
     * @return bool
     */
    public static function can_stream_record($moduleinstance)
    {
        // Switched on for this activity.
        if (empty($moduleinstance->streamingrecord)) {
            return false;
        }
        // The streaming recorder is audio only, and cannot take an uploaded file.
        if ($moduleinstance->recordertype != constants::REC_AUDIO || $moduleinstance->recorderskin == constants::SKIN_UPLOAD) {
            return false;
        }
        if (!self::can_transcribe($moduleinstance)) {
            return false;
        }
        // Only the sequences a teacher can choose today that have a record step. The legacy PRTM and PRMT preload
        // an automatic transcript into the transcribe step from S3, which streaming does not provide. Compare the
        // steps exactly: steps_to_sequence() reports PRM for any layout it does not recognise.
        $streamable = false;
        foreach ([constants::M_SEQ_PRM, constants::M_SEQ_RM, constants::M_SEQ_PTRM] as $sequence) {
            $steps = self::sequence_to_steps((object) ['activitysteps' => $sequence]);
            $same = true;
            for ($i = 1; $i <= 5; $i++) {
                if ((int) $steps->{'step' . $i} !== (int) ($moduleinstance->{'step' . $i} ?? constants::M_STEP_NONE)) {
                    $same = false;
                    break;
                }
            }
            if ($same) {
                $streamable = true;
                break;
            }
        }
        // The language is not checked here. It decides whether a streaming token is issued
        // (fetch_streaming_recorder_data), not which recorder the step uses: the browser's own speech recognition
        // covers many more languages, and the page falls back to the iframe when it has neither.
        return $streamable;
    }

    /**
     * Whether a streaming speech provider can transcribe a Solo language.
     *
     * AssemblyAI (ttstreamer.js) picks its model from the first two letters: English, or the multilingual model,
     * which covers Spanish, French, German, Italian and Portuguese. Azure (ttazure.js) is passed the locale as is,
     * so the locale must be one Azure lists for speech to text. Checked against Microsoft's table dated 2026-08-18:
     * every Solo locale is there except en-WL, en-AB, mi-NZ and no-NO (Azure uses nb-NO).
     *
     * @param string $tokentype 'assemblyai' or 'azure'
     * @param string $language A Solo language code, eg 'en-US'
     * @return bool
     */
    public static function streaming_supports_language($tokentype, $language)
    {
        switch ($tokentype) {
            case 'assemblyai':
                return in_array(substr($language, 0, 2), ['en', 'es', 'fr', 'de', 'it', 'pt']);
            case 'azure':
                $unsupported = [constants::M_LANG_ENWL, constants::M_LANG_ENAB, constants::M_LANG_MINZ,
                    constants::M_LANG_NONO];
                return array_key_exists($language, self::get_lang_options()) && !in_array($language, $unsupported);
            default:
                return false;
        }
    }

    // We need a Poodll token to make all this recording and transcripts happen
    public static function fetch_token($apiuser, $apisecret, $force = false)
    {

        $cache = \cache::make_from_params(\cache_store::MODE_APPLICATION, constants::M_COMPONENT, 'token');
        $tokenobject = $cache->get('recentpoodlltoken');
        $tokenuser = $cache->get('recentpoodlluser');
        $apiuser = self::super_trim($apiuser);
        $apisecret = self::super_trim($apisecret);
        $now = time();

        // if we got a token and its less than expiry time
        // use the cached one
        if ($tokenobject && $tokenuser && $tokenuser == $apiuser && !$force) {
            if ($tokenobject->validuntil == 0 || $tokenobject->validuntil > $now) {
                // $hoursleft= ($tokenobject->validuntil-$now) / (60*60);
                return $tokenobject->token;
            }
        }

        // Send the request & save response to $resp

        $tokenurl = self::get_cloud_poodll_server() . "/local/cpapi/poodlltoken.php";
        $postdata = [
            'username' => $apiuser,
            'password' => $apisecret,
            'service' => 'cloud_poodll',
        ];
        $tokenresponse = self::curl_fetch($tokenurl, $postdata);
        if ($tokenresponse) {
            $respobject = json_decode($tokenresponse);
            if ($respobject && property_exists($respobject, 'token')) {
                $token = $respobject->token;
                // store the expiry timestamp and adjust it for diffs between our server times
                if ($respobject->validuntil) {
                    $validuntil = $respobject->validuntil - ($respobject->poodlltime - $now);
                    // we refresh one hour out, to prevent any overlap
                    $validuntil = $validuntil - (1 * HOURSECS);
                } else {
                    $validuntil = 0;
                }

                $tillrefreshhoursleft = ($validuntil - $now) / (60 * 60);

                // cache the token
                $tokenobject = new \stdClass();
                $tokenobject->token = $token;
                $tokenobject->validuntil = $validuntil;
                $tokenobject->subs = false;
                $tokenobject->apps = false;
                $tokenobject->sites = false;
                if (property_exists($respobject, 'subs')) {
                    $tokenobject->subs = $respobject->subs;
                }
                if (property_exists($respobject, 'apps')) {
                    $tokenobject->apps = $respobject->apps;
                }
                if (property_exists($respobject, 'sites')) {
                    $tokenobject->sites = $respobject->sites;
                }

                $cache->set('recentpoodlltoken', $tokenobject);
                $cache->set('recentpoodlluser', $apiuser);

            } else {
                $token = '';
                if ($respobject && property_exists($respobject, 'error')) {
                    // ERROR = $resp_object->error
                }
            }
        } else {
            $token = '';
        }
        return $token;
    }

    // check token and tokenobject(from cache)
    // return error message or blank if its all ok
    public static function fetch_token_error($token)
    {
        global $CFG;

        // check token authenticated
        if (empty($token)) {
            $message = get_string(
                'novalidcredentials',
                constants::M_COMPONENT,
                $CFG->wwwroot . constants::M_PLUGINSETTINGS
            );
            return $message;
        }

        // Fetch from cache and process the results and display.
        $cache = \cache::make_from_params(\cache_store::MODE_APPLICATION, constants::M_COMPONENT, 'token');
        $tokenobject = $cache->get('recentpoodlltoken');

        // we should not get here if there is no token, but lets gracefully die, [v unlikely]
        if (!($tokenobject)) {
            $message = get_string('notokenincache', constants::M_COMPONENT);
            return $message;
        }

        // We have an object but its no good, creds were wrong ..or something. [v unlikely]
        if (!property_exists($tokenobject, 'token') || empty($tokenobject->token)) {
            $message = get_string('credentialsinvalid', constants::M_COMPONENT);
            return $message;
        }
        // if we do not have subs.
        if (!property_exists($tokenobject, 'subs')) {
            $message = get_string('nosubscriptions', constants::M_COMPONENT);
            return $message;
        }
        // Is app authorised?
        if (!property_exists($tokenobject, 'apps') || !in_array(constants::M_COMPONENT, $tokenobject->apps)) {
            $message = get_string('appnotauthorised', constants::M_COMPONENT);
            return $message;
        }

        // just return empty if there is no error.
        return '';
    }


    public static function fetch_media_urls($contextid, $filearea, $itemid)
    {
        // get question audio div (not so easy)
        $fs = get_file_storage();
        $files = $fs->get_area_files($contextid, constants::M_COMPONENT, $filearea, $itemid);
        $urls = [];
        foreach ($files as $file) {
            $filename = $file->get_filename();
            if ($filename == '.') {
                continue;
            }
            $filepath = '/';
            $mediaurl = \moodle_url::make_pluginfile_url(
                $contextid,
                constants::M_COMPONENT,
                $filearea,
                $itemid,
                $filepath,
                $filename
            );
            $urls[] = $mediaurl->__toString();

        }
        return $urls;
    }

    public static function fetch_duration_from_transcript($jsontranscript)
    {
        $transcript = json_decode($jsontranscript);
        $titems = $transcript->results->items;
        $twords = [];
        foreach ($titems as $titem) {
            if ($titem->type == 'pronunciation') {
                $twords[] = $titem;
            }
        }
        $lastindex = count($twords);
        if ($lastindex > 0) {
            return $twords[$lastindex - 1]->end_time;
        } else {
            return 0;
        }
    }

    public static function get_skin_options()
    {
        $recoptions = [
            constants::SKIN_PLAIN => get_string("skinplain", constants::M_COMPONENT),
            constants::SKIN_BMR => get_string("skinbmr", constants::M_COMPONENT),
            constants::SKIN_123 => get_string("skin123", constants::M_COMPONENT),
            constants::SKIN_FRESH => get_string("skinfresh", constants::M_COMPONENT),
            constants::SKIN_ONCE => get_string("skinonce", constants::M_COMPONENT),
            constants::SKIN_UPLOAD => get_string("skinupload", constants::M_COMPONENT),
            constants::SKIN_SOLO => get_string("skinsolo", constants::M_COMPONENT)
        ];
        return $recoptions;
    }

    public static function get_recorders_options()
    {
        $recoptions = [
            constants::REC_AUDIO => get_string("recorderaudio", constants::M_COMPONENT),
            constants::REC_VIDEO => get_string("recordervideo", constants::M_COMPONENT)
        ];
        return $recoptions;
    }

    public static function is_textonlysubmission($moduleinstance)
    {
        if (
            (int) $moduleinstance->step1 !== constants::M_STEP_RECORD &&
            (int) $moduleinstance->step2 !== constants::M_STEP_RECORD &&
            (int) $moduleinstance->step3 !== constants::M_STEP_RECORD &&
            (int) $moduleinstance->step4 !== constants::M_STEP_RECORD
        ) {
            return true;
        } else {
            return false;
        }
    }

    public static function fetch_total_step_count($moduleinstance, $context)
    {
        for ($step = 1; $step < 6; $step++) {

            switch ($moduleinstance->{'step' . $step}) {
                case constants::STEP_NONE:
                    return $step - 1;
                case constants::STEP_MODEL:
                    if (self::has_modelanswer_media($moduleinstance, $context) === false) {
                        return $step - 1;
                    }
                    break;
            }
        }
        // This would mean all steps are set
        return 5;
    }

    public static function has_modelanswer_media($moduleinstance, $context)
    {
        if (!empty(self::super_trim($moduleinstance->modelytid))) {
            return true;
        }
        if (!empty(self::super_trim($moduleinstance->modeliframe))) {
            return true;
        }
        if (!empty(self::super_trim($moduleinstance->modeltts))) {
            return true;
        }
        if (!empty(self::super_trim($moduleinstance->modeltext))) {
            return true;
        }
        $itemid = 0;
        $filearea = 'modelmedia';
        $mediaurls = self::fetch_media_urls($context->id, $filearea, $itemid);
        if ($mediaurls && count($mediaurls) > 0) {
            return true;
        }
        return false;
    }

    public static function get_steplabel($step)
    {
        switch ($step) {
            case constants::STEP_PREPARE:
                return get_string('userselections', constants::M_COMPONENT);
            case constants::STEP_MEDIARECORDING:
                return get_string('voicerecording', constants::M_COMPONENT);
            case constants::STEP_SELFTRANSCRIBE:
                return get_string('selftranscribe', constants::M_COMPONENT);
            case constants::STEP_MODEL:
                return get_string('modelanswer', constants::M_COMPONENT);
            default:
                return '';
        }
    }

    public static function get_grade_element_options()
    {
        $options = [];
        for ($x = 0; $x < 101; $x++) {
            $options[$x] = $x;
        }
        return $options;
    }

    public static function get_suggestionsgrade_options()
    {
        return [
            constants::SUGGEST_GRADE_NONE => get_string("suggestionsgrade_none", constants::M_COMPONENT),
            constants::SUGGEST_GRADE_USE => get_string("suggestionsgrade_use", constants::M_COMPONENT),
        ];
    }

    public static function get_word_count_options()
    {
        return [
            "totalunique" => get_string("totalunique", constants::M_COMPONENT),
            "totalwords" => get_string("totalwords", constants::M_COMPONENT),
        ];
    }

    public static function get_region_options()
    {
        return [
            "useast1" => get_string("useast1", constants::M_COMPONENT),
            "tokyo" => get_string("tokyo", constants::M_COMPONENT),
            "sydney" => get_string("sydney", constants::M_COMPONENT),
            "dublin" => get_string("dublin", constants::M_COMPONENT),
            "ottawa" => get_string("ottawa", constants::M_COMPONENT),
            "frankfurt" => get_string("frankfurt", constants::M_COMPONENT),
            "london" => get_string("london", constants::M_COMPONENT),
            "saopaulo" => get_string("saopaulo", constants::M_COMPONENT),
            "singapore" => get_string("singapore", constants::M_COMPONENT),
            "mumbai" => get_string("mumbai", constants::M_COMPONENT),
            "capetown" => get_string("capetown", constants::M_COMPONENT),
            "bahrain" => get_string("bahrain", constants::M_COMPONENT),
            "ningxia" => get_string("ningxia", constants::M_COMPONENT),
        ];
    }

    public static function get_expiredays_options()
    {
        return [
            "1" => "1",
            "3" => "3",
            "7" => "7",
            "30" => "30",
            "90" => "90",
            "180" => "180",
            "365" => "365",
            "730" => "730",
            "9999" => get_string('forever', constants::M_COMPONENT),
        ];
    }


    public static function fetch_options_transcribers()
    {
        $options =
            [constants::TRANSCRIBER_OPEN => get_string("transcriber_open", constants::M_COMPONENT)];
        return $options;
    }

    public static function get_layout_options()
    {
        return [
            constants::M_LAYOUT_NARROW => get_string('layout_narrow', constants::M_COMPONENT),
            constants::M_LAYOUT_STANDARD => get_string('layout_standard', constants::M_COMPONENT),
        ];

    }

    public static function get_show_options()
    {
        return [
            0 => get_string('showopts_no', constants::M_COMPONENT),
            1 => get_string('showopts_yes', constants::M_COMPONENT),
        ];
    }

    public static function get_ttsspeed_options()
    {
        return [
            constants::TTSSPEED_MEDIUM => get_string("mediumspeed", constants::M_COMPONENT),
            constants::TTSSPEED_SLOW => get_string("slowspeed", constants::M_COMPONENT),
            constants::TTSSPEED_XSLOW => get_string("extraslowspeed", constants::M_COMPONENT),
        ];
    }
    public static function get_lang_options()
    {

        // we decided to limit this to what we can process and use langtool for:
        // https://dev.languagetool.org/languages

        return [
            constants::M_LANG_ARAE => get_string('ar-ae', constants::M_COMPONENT),
            constants::M_LANG_ARSA => get_string('ar-sa', constants::M_COMPONENT),
            constants::M_LANG_EUES => get_string('eu-es', constants::M_COMPONENT),
            constants::M_LANG_BGBG => get_string('bg-bg', constants::M_COMPONENT),
            constants::M_LANG_HRHR => get_string('hr-hr', constants::M_COMPONENT),
            constants::M_LANG_ZHCN => get_string('zh-cn', constants::M_COMPONENT),
            constants::M_LANG_CSCZ => get_string('cs-cz', constants::M_COMPONENT),
            constants::M_LANG_DADK => get_string('da-dk', constants::M_COMPONENT),
            constants::M_LANG_NLNL => get_string('nl-nl', constants::M_COMPONENT),
            constants::M_LANG_NLBE => get_string('nl-be', constants::M_COMPONENT),
            constants::M_LANG_ENUS => get_string('en-us', constants::M_COMPONENT),
            constants::M_LANG_ENGB => get_string('en-gb', constants::M_COMPONENT),
            constants::M_LANG_ENAU => get_string('en-au', constants::M_COMPONENT),
            constants::M_LANG_ENIN => get_string('en-in', constants::M_COMPONENT),
            constants::M_LANG_ENIE => get_string('en-ie', constants::M_COMPONENT),
            constants::M_LANG_ENNZ => get_string('en-nz', constants::M_COMPONENT),
            constants::M_LANG_ENZA => get_string('en-za', constants::M_COMPONENT),
            constants::M_LANG_ENWL => get_string('en-wl', constants::M_COMPONENT),
            constants::M_LANG_ENAB => get_string('en-ab', constants::M_COMPONENT),
            constants::M_LANG_FAIR => get_string('fa-ir', constants::M_COMPONENT),
            constants::M_LANG_FILPH => get_string('fil-ph', constants::M_COMPONENT),
            constants::M_LANG_FIFI => get_string('fi-fi', constants::M_COMPONENT),
            constants::M_LANG_FRCA => get_string('fr-ca', constants::M_COMPONENT),
            constants::M_LANG_FRFR => get_string('fr-fr', constants::M_COMPONENT),
            constants::M_LANG_DEDE => get_string('de-de', constants::M_COMPONENT),
            constants::M_LANG_DECH => get_string('de-ch', constants::M_COMPONENT),
            constants::M_LANG_DEAT => get_string('de-at', constants::M_COMPONENT),
            constants::M_LANG_ELGR => get_string('el-gr', constants::M_COMPONENT),
            constants::M_LANG_HIIN => get_string('hi-in', constants::M_COMPONENT),
            constants::M_LANG_HEIL => get_string('he-il', constants::M_COMPONENT),
            constants::M_LANG_HUHU => get_string('hu-hu', constants::M_COMPONENT),
            constants::M_LANG_IDID => get_string('id-id', constants::M_COMPONENT),
            constants::M_LANG_ISIS => get_string('is-is', constants::M_COMPONENT),
            constants::M_LANG_ITIT => get_string('it-it', constants::M_COMPONENT),
            constants::M_LANG_JAJP => get_string('ja-jp', constants::M_COMPONENT),
            constants::M_LANG_KOKR => get_string('ko-kr', constants::M_COMPONENT),
            constants::M_LANG_LTLT => get_string('lt-lt', constants::M_COMPONENT),
            constants::M_LANG_LVLV => get_string('lv-lv', constants::M_COMPONENT),
            constants::M_LANG_MINZ => get_string('mi-nz', constants::M_COMPONENT),
            constants::M_LANG_MSMY => get_string('ms-my', constants::M_COMPONENT),
            constants::M_LANG_MKMK => get_string('mk-mk', constants::M_COMPONENT),
            constants::M_LANG_NONO => get_string('no-no', constants::M_COMPONENT),
            constants::M_LANG_PLPL => get_string('pl-pl', constants::M_COMPONENT),
            constants::M_LANG_PTBR => get_string('pt-br', constants::M_COMPONENT),
            constants::M_LANG_PTPT => get_string('pt-pt', constants::M_COMPONENT),
            constants::M_LANG_RORO => get_string('ro-ro', constants::M_COMPONENT),
            constants::M_LANG_RURU => get_string('ru-ru', constants::M_COMPONENT),
            constants::M_LANG_ESUS => get_string('es-us', constants::M_COMPONENT),
            constants::M_LANG_ESES => get_string('es-es', constants::M_COMPONENT),
            constants::M_LANG_SKSK => get_string('sk-sk', constants::M_COMPONENT),
            constants::M_LANG_SLSI => get_string('sl-si', constants::M_COMPONENT),
            constants::M_LANG_SRRS => get_string('sr-rs', constants::M_COMPONENT),
            constants::M_LANG_SVSE => get_string('sv-se', constants::M_COMPONENT),
            constants::M_LANG_TAIN => get_string('ta-in', constants::M_COMPONENT),
            constants::M_LANG_TEIN => get_string('te-in', constants::M_COMPONENT),
            constants::M_LANG_TRTR => get_string('tr-tr', constants::M_COMPONENT),
            constants::M_LANG_UKUA => get_string('uk-ua', constants::M_COMPONENT),
            constants::M_LANG_VIVN => get_string('vi-vn', constants::M_COMPONENT),

        ];
    }

    /**
     * The AI instruction presets the site admin has set up, for a preset select menu.
     *
     * Slots without a name are left out. The first option, 0, means "no preset".
     *
     * @param string $prompttype grading or feedback, one of constants::AIPROMPT_TYPES
     * @return array preset number => preset name
     */
    public static function get_aiprompt_options(string $prompttype): array {
        $options = [0 => '--'];
        if (!in_array($prompttype, constants::AIPROMPT_TYPES, true)) {
            return $options;
        }
        $config = get_config(constants::M_COMPONENT);
        for ($i = 1; $i <= constants::MAX_AI_PROMPTS; $i++) {
            $heading = trim($config->{$prompttype . 'promptheading_' . $i} ?? '');
            if ($heading !== '') {
                $options[$i] = format_string($heading);
            }
        }
        return $options;
    }

    /**
     * The text of one AI instruction preset.
     *
     * @param string $prompttype grading or feedback, one of constants::AIPROMPT_TYPES
     * @param int $promptid the preset number, 1 to constants::MAX_AI_PROMPTS
     * @return string the instructions, or '' if there is no such preset
     */
    public static function get_aiprompt_text(string $prompttype, int $promptid): string {
        if (!in_array($prompttype, constants::AIPROMPT_TYPES, true) || $promptid < 1 || $promptid > constants::MAX_AI_PROMPTS) {
            return '';
        }
        return (string) get_config(constants::M_COMPONENT, $prompttype . 'prompt_' . $promptid);
    }

    /**
     * The target level options for the activity settings.
     *
     * @return array stored value => label, starting with '' for no level
     */
    public static function get_targetlevel_options(): array {
        return ['' => get_string('targetlevel_none', constants::M_COMPONENT)] + constants::TARGETLEVELS;
    }

    /**
     * The placeholders that a text uses, from constants::AI_PLACEHOLDERS.
     *
     * Only the exact tokens count: any other text in braces is not a placeholder.
     *
     * @param string|null $text AI grade or feedback instructions
     * @return string[] the placeholders found, in the order of constants::AI_PLACEHOLDERS
     */
    public static function find_ai_placeholders(?string $text): array {
        $found = [];
        if ($text === null || $text === '') {
            return $found;
        }
        foreach (array_keys(constants::AI_PLACEHOLDERS) as $placeholder) {
            if (strpos($text, $placeholder) !== false) {
                $found[] = $placeholder;
            }
        }
        return $found;
    }

    /**
     * The feedback language as the AI instructions' {feedback language} placeholder says it.
     *
     * A language name, such as "Japanese". When feedback is in the activity language (or none is set), it is
     * "easy" and the activity language, such as "easy English", so that a learner can follow it. Only the
     * placeholder says this: instructions that do not use it are sent as they are.
     *
     * @param string|null $feedbacklanguage a language code such as ja-JP, after the student's native language preference
     * @param string|null $targetlanguage the activity language code, such as en-US
     * @return string
     */
    public static function fetch_feedback_language_for_prompt(?string $feedbacklanguage, ?string $targetlanguage): string {
        $feedbacklanguage = (string) $feedbacklanguage;
        $targetlanguage = (string) $targetlanguage;
        if ($targetlanguage === '') {
            return \mod_solo\local\aiprompts::language_name($feedbacklanguage);
        }
        // This is prompt text, which is in English like the rest of the prompt, so it is not a language string.
        $easy = 'easy ' . \mod_solo\local\aiprompts::language_name($targetlanguage);
        // The '0' value is the "--" option: no feedback language.
        if ($feedbacklanguage === '' || $feedbacklanguage === '0') {
            return $easy;
        }
        // Compare the base language, so that en-GB and en-US count as the same.
        $basefeedback = strtolower(explode('-', str_replace('_', '-', $feedbacklanguage))[0]);
        $basetarget = strtolower(explode('-', str_replace('_', '-', $targetlanguage))[0]);
        if ($basefeedback === $basetarget) {
            return $easy;
        }
        return \mod_solo\local\aiprompts::language_name($feedbacklanguage);
    }

    /**
     * Fill in the placeholders in AI grade and feedback instructions from the activity's settings.
     *
     * Only the exact tokens in constants::AI_PLACEHOLDERS are replaced, in one pass, so a setting that itself
     * contains a token is not filled in again. Instructions without placeholders are returned unchanged, so an
     * activity that does not use them sends the AI exactly what it did before. An empty setting becomes ''.
     *
     * @param \stdClass $instructions markscheme, feedbackscheme and feedbacklanguage (a code); other fields are kept
     * @param \stdClass $source the activity's settings: speakingtopic, modelanswer, targetwords, gradewordgoal,
     *     aidata1, aidata2, targetlevel. The module instance, or the same fields from the settings form.
     * @param string|null $targetlanguage the activity language code, such as en-US
     * @return \stdClass a copy of $instructions with markscheme and feedbackscheme filled in
     */
    public static function prepare_ai_instructions(\stdClass $instructions, \stdClass $source, ?string $targetlanguage): \stdClass {
        $prepared = clone $instructions;
        $texts = ['markscheme', 'feedbackscheme'];
        $used = [];
        foreach ($texts as $field) {
            $used = array_merge($used, self::find_ai_placeholders($prepared->{$field} ?? null));
        }
        if (!$used) {
            return $prepared;
        }

        $value = function (string $field) use ($source): string {
            return trim((string) ($source->{$field} ?? ''));
        };
        $targetwords = preg_split('/[,\r\n]+/', $value('targetwords'), -1, PREG_SPLIT_NO_EMPTY);
        $targetwords = array_unique(array_filter(array_map('trim', $targetwords), 'strlen'));
        $replacements = [
            '{topic}' => trim(strip_tags($value('speakingtopic'))),
            '{model answer}' => $value('modelanswer'),
            '{target words}' => implode(', ', $targetwords),
            '{word goal}' => (string) (int) $value('gradewordgoal'),
            '{ai data1}' => $value('aidata1'),
            '{ai data2}' => $value('aidata2'),
            '{level}' => constants::TARGETLEVELS[$value('targetlevel')] ?? '',
            '{feedback language}' => self::fetch_feedback_language_for_prompt(
                $prepared->feedbacklanguage ?? '',
                $targetlanguage
            ),
        ];
        foreach ($texts as $field) {
            if (isset($prepared->{$field}) && $prepared->{$field} !== '') {
                $prepared->{$field} = strtr($prepared->{$field}, $replacements);
            }
        }
        return $prepared;
    }

    /**
     * Check the AI instruction settings: the target level, and that every placeholder the instructions use has a
     * setting to fill it from.
     *
     * For the activity settings form and the setup tab. A placeholder whose setting is empty would reach the AI as
     * nothing, so the form is not saved until the setting is filled in or the placeholder removed. {word goal} and
     * {feedback language} always have a value. A setting that is not in the form data is not checked.
     *
     * @param array $data the submitted form data
     * @return array form element name => error message
     */
    public static function validate_ai_settings(array $data): array {
        // The settings that can be empty, and the string of each one's label in the form.
        $labels = [
            'speakingtopic' => 'speakingtopic',
            'modelanswer' => 'modelanswer',
            'targetwords' => 'topictargetwords',
            'aidata1' => 'aidata1',
            'aidata2' => 'aidata2',
            'targetlevel' => 'targetlevel',
        ];
        $errors = [];
        if (!empty($data['targetlevel']) && !array_key_exists($data['targetlevel'], constants::TARGETLEVELS)) {
            $errors['targetlevel'] = get_string('invaliddata', 'error');
        }
        foreach (['markscheme', 'feedbackscheme'] as $instructionsfield) {
            $messages = [];
            foreach (self::find_ai_placeholders($data[$instructionsfield] ?? '') as $placeholder) {
                $source = constants::AI_PLACEHOLDERS[$placeholder];
                if (!isset($labels[$source]) || !array_key_exists($source, $data)) {
                    continue;
                }
                if (trim((string) $data[$source]) === '') {
                    $messages[] = get_string('placeholderneedsfield', constants::M_COMPONENT, [
                        'placeholder' => $placeholder,
                        'field' => get_string($labels[$source], constants::M_COMPONENT),
                    ]);
                }
            }
            if ($messages) {
                $errors[$instructionsfield] = implode(' ', $messages);
            }
        }
        return $errors;
    }

    public static function get_aifeedback_lang_options()
    {
        $otherlangs = [
            constants::M_LANG_ASIN => get_string('as-in', constants::M_COMPONENT),
            constants::M_LANG_AWAW => get_string('aw-aw', constants::M_COMPONENT),
            constants::M_LANG_BNIN => get_string('bn-in', constants::M_COMPONENT),
            constants::M_LANG_BHIN => get_string('bh-in', constants::M_COMPONENT),
            constants::M_LANG_GUIN => get_string('gu-in', constants::M_COMPONENT),
            constants::M_LANG_KNIN => get_string('kn-in', constants::M_COMPONENT),
            constants::M_LANG_MLIN => get_string('ml-in', constants::M_COMPONENT),
            constants::M_LANG_MRIN => get_string('mr-in', constants::M_COMPONENT),
            constants::M_LANG_MWIN => get_string('mw-in', constants::M_COMPONENT),
            constants::M_LANG_ORIN => get_string('or-in', constants::M_COMPONENT),
            constants::M_LANG_PAING => get_string('pa-ing', constants::M_COMPONENT),
            constants::M_LANG_PAIN => get_string('pa-in', constants::M_COMPONENT),
            constants::M_LANG_SAIN => get_string('sa-in', constants::M_COMPONENT),
            constants::M_LANG_URIN => get_string('ur-in', constants::M_COMPONENT),
        ];
        return self::get_lang_options() + $otherlangs;
    }

    public static function fetch_topic_levels()
    {
        return [
            constants::M_TOPICLEVEL_COURSE => get_string('topiclevelcourse', constants::M_COMPONENT),
            constants::M_TOPICLEVEL_CUSTOM => get_string('topiclevelcustom', constants::M_COMPONENT),
        ];

    }

    public static function get_starrating_options()
    {
        return [
            constants::M_STAR_RATING_USE => get_string('starrating_use', constants::M_COMPONENT),
            constants::M_STAR_RATING_NONE => get_string('starrating_none', constants::M_COMPONENT),
            constants::M_STAR_RATING_HIDE => get_string('starrating_hide', constants::M_COMPONENT),
        ];
    }

    public static function get_conversationlength_options()
    {
        return [
            '0' => get_string('notimelimit', constants::M_COMPONENT),
            '1' => get_string('xminutes', constants::M_COMPONENT, 1),
            '2' => get_string('xminutes', constants::M_COMPONENT, 2),
            '3' => get_string('xminutes', constants::M_COMPONENT, 3),
            '4' => get_string('xminutes', constants::M_COMPONENT, 4),
            '5' => get_string('xminutes', constants::M_COMPONENT, 5),
            '6' => get_string('xminutes', constants::M_COMPONENT, 6),
            '7' => get_string('xminutes', constants::M_COMPONENT, 7),
            '8' => get_string('xminutes', constants::M_COMPONENT, 8),
            '9' => get_string('xminutes', constants::M_COMPONENT, 9),
            '10' => get_string('xminutes', constants::M_COMPONENT, 10),
        ];

    }

    public static function fetch_fonticon($fonticon, $size = 'fa-2x')
    {
        if (empty($fonticon)) {
            return '';
        }
        if (strlen($fonticon) < 5) {
            return $fonticon;
        }
        return '<i class="fa ' . $fonticon . ' ' . $size . '"></i>';
    }

    // grading stuff
    public static function fetch_bonus_grade_options()
    {
        return [
            '--' => '--',
            'bigword' => get_string('bigword', constants::M_COMPONENT),
            // 'spellingmistake'=>get_string('spellingmistake',constants::M_COMPONENT),
            // 'grammarmistake'=>get_string('grammarmistake',constants::M_COMPONENT),
            'targetwordspoken' => get_string('targetwordspoken', constants::M_COMPONENT),
            'sentence' => get_string('sentence', constants::M_COMPONENT),
            'ideacount' => get_string('ideacount', constants::M_COMPONENT),
        ];
    }

    public static function fetch_factor_options()
    {
        return [
            '*' => '*',
            '+' => '+',
        ];
    }

    public static function fetch_ratio_grade_options()
    {
        return [
            '--' => '--',
            // 'spelling'=>get_string('stats_autospellscore',constants::M_COMPONENT),
            // 'grammar'=>get_string('stats_autogrammarscore',constants::M_COMPONENT),
            'accuracy' => get_string('stats_aiaccuracy', constants::M_COMPONENT),
        ];
    }

    public static function fetch_ai_grade_options()
    {
        return [
            constants::AIGRADE_NONE => '--',
            constants::AIGRADE_USE => get_string('stats_aigrade', constants::M_COMPONENT),
        ];
    }

    public static function fetch_relevance_options()
    {
        return [
            constants::RELEVANCE_NONE => '--',
            constants::RELEVANCE_MODEL => get_string('relevance_model', constants::M_COMPONENT),
            constants::RELEVANCE_QUESTION => get_string('relevance_question', constants::M_COMPONENT),
        ];
    }

    public static function get_relevancegrade_options()
    {
        return [
            constants::RELEVANCE_NONE => get_string("relevance_none", constants::M_COMPONENT),
            constants::RELEVANCE_BROAD => get_string("relevance_broad", constants::M_COMPONENT),
            constants::RELEVANCE_QUITE => get_string("relevance_quite", constants::M_COMPONENT),
            constants::RELEVANCE_VERY => get_string("relevance_very", constants::M_COMPONENT),
            constants::RELEVANCE_EXTREME => get_string("relevance_extreme", constants::M_COMPONENT),
        ];
    }

    /*
     * 2023/05/13 To DO - delete this function
     */
    public static function fetch_spellingerrors($stats, $transcript)
    {
        $spellingerrors = [];
        $usetranscript = diff::cleanText($transcript);
        // sanity check
        if (empty($usetranscript) || !self::is_json($stats->autospell)) {
            return $spellingerrors;
        }

        // return errors
        $spellobj = json_decode($stats->autospell);
        if ($spellobj->status) {
            $spellarray = $spellobj->data->results;
            $wordarray = explode(' ', $usetranscript);
            for ($index = 0; $index < count($spellarray); $index++) {
                if (!$spellarray[$index]) {
                    $spellingerrors[] = $wordarray[$index];
                }
            }
        }
        return $spellingerrors;

    }

    /*
     * 2023/05/13 To DO - delete this function
     */
    public static function fetch_grammarerrors($stats, $transcript)
    {
        $usetranscript = diff::cleanText($transcript);
        // sanity check
        if (empty($usetranscript) || !self::is_json($stats->autogrammar)) {
            return [];
        }

        // return errors
        $grammarobj = json_decode($stats->autogrammar);
        return $grammarobj->matches;

    }


    /**
     * fetch a summary of rubric grade for the student
     *
     * @param \context_module| $modulecontext
     * @param \stdClass| $moduleinstance
     * @param \stdClass| $attempt
     * @return string rubric results
     */
    public static function display_studentgrade($modulecontext, $moduleinstance, $attempt, $gradinginfo, $starrating = false)
    {
        global $PAGE;

        $gradingitem = null;
        $gradebookgrade = null;
        if (isset($gradinginfo->items[0])) {
            $gradingitem = $gradinginfo->items[0];
            $gradebookgrade = $gradingitem->grades[$attempt->userid];
        }

        $gradefordisplay = null;
        $gradeddate = null;
        $grader = null;
        $gradingmanager = \get_grading_manager($modulecontext, constants::M_COMPONENT, 'solo');
        $gradingdisabled = false;
        $gradeid = $attempt->id;

        $method = $gradingmanager->get_active_method();
        if ($method == 'rubric') {
            if ($controller = $gradingmanager->get_active_controller()) {
                $menu = \mod_solo\utils::make_grades_menu($moduleinstance->grade);
                $controller->set_grade_range($menu, $moduleinstance->grade > 0);
                $gradefordisplay = $controller->render_grade(
                    $PAGE,
                    $gradeid,
                    $gradingitem,
                    $gradebookgrade->str_long_grade,
                    $gradingdisabled
                );
            } else {
                $gradefordisplay = 'no grade available';
            }
        } else {
            // star rating
            if ($starrating) {
                $onlyhalf = false;
                switch (true) {
                    case $attempt->grade > 89:
                        $message = get_string('rating_excellent', constants::M_COMPONENT);
                        $stars = 5;
                        break;
                    case $attempt->grade > 79:
                        $message = get_string('rating_excellent', constants::M_COMPONENT);
                        $onlyhalf = true;
                        $stars = 5;
                        break;
                    case $attempt->grade > 69:
                        $message = get_string('rating_verygood', constants::M_COMPONENT);
                        $stars = 4;
                        break;
                    case $attempt->grade > 59:
                        $message = get_string('rating_verygood', constants::M_COMPONENT);
                        $onlyhalf = true;
                        $stars = 4;
                        break;
                    case $attempt->grade > 49:
                        $message = get_string('rating_good', constants::M_COMPONENT);
                        $stars = 3;
                        break;
                    case $attempt->grade > 39:
                        $message = get_string('rating_good', constants::M_COMPONENT);
                        $onlyhalf = true;
                        $stars = 3;
                        break;
                    case $attempt->grade > 29:
                        $message = get_string('rating_fair', constants::M_COMPONENT);
                        $stars = 2;
                        break;
                    case $attempt->grade > 19:
                        $message = get_string('rating_fair', constants::M_COMPONENT);
                        $onlyhalf = true;
                        $stars = 2;
                        break;
                    case $attempt->grade > 9:
                        $message = get_string('rating_fair', constants::M_COMPONENT);
                        $stars = 1;
                        break;
                    default:
                        $message = get_string('rating_poor', constants::M_COMPONENT);
                        $onlyhalf = true;
                        $stars = 1;
                }
                $displaystars = '';
                for ($i = 0; $i < 5; $i++) {
                    if ($i < $stars) {
                        if ($onlyhalf && $i == $stars - 1) {
                            $displaystars .= '<div class="mod_solo_reports_star_half"></div>';
                        } else {
                            $displaystars .= '<div class="mod_solo_reports_star_on"></div>';
                        }
                    } else {
                        $displaystars .= '<div class="mod_solo_reports_star_off"></div>';
                    }
                }
                $gradefordisplay = \html_writer::div(
                    \html_writer::div($message . '<div class="mod_solo_reports_stars_content">' . $displaystars . '</div>', 'mod_solo_evalstars'),
                    'mod_solo_reports_stars_container'
                );
            } else {
                $gradefordisplay = get_string('gradelabel', constants::M_COMPONENT, $attempt->grade);
            }
        }
        return $gradefordisplay;
    }



    /**
     * Get an instance of a grading form if advanced grading is enabled.
     * This is specific to the assignment, marker and student.
     *
     * @param int $userid - The student userid
     * @param stdClass|false $grade - The grade record
     * @param bool $gradingdisabled
     * @return mixed gradingform_instance|null $gradinginstance
     */
    public static function get_grading_instance($gradeid, $gradingdisabled, $moduleinstance, $context)
    {
        global $CFG, $USER;

        $raterid = $USER->id;

        $grademenu = \mod_solo\utils::make_grades_menu($moduleinstance->grade);
        $allowgradedecimals = $moduleinstance->grade > 0;

        $advancedgradingwarning = false;

        // necessary for M3.3
        require_once($CFG->dirroot . '/grade/grading/lib.php');

        $gradingmanager = \get_grading_manager($context, constants::M_COMPONENT, 'solo');
        $gradinginstance = null;
        if ($gradingmethod = $gradingmanager->get_active_method()) {
            $controller = $gradingmanager->get_controller($gradingmethod);
            if ($controller->is_form_available()) {
                $itemid = null;
                if ($gradeid && $gradeid > 0) {
                    $itemid = $gradeid;
                }
                if ($gradingdisabled && $itemid) {
                    $gradinginstance = $controller->get_current_instance($raterid, $itemid);
                } else if (!$gradingdisabled) {
                    $instanceid = optional_param('advancedgradinginstanceid', 0, PARAM_INT);
                    $gradinginstance = $controller->get_or_create_instance(
                        $instanceid,
                        $raterid,
                        $itemid
                    );
                }
            } else {
                $advancedgradingwarning = $controller->form_unavailable_notification();
            }
        }
        if ($gradinginstance) {
            $gradinginstance->get_controller()->set_grade_range($grademenu, $allowgradedecimals);
        }
        return $gradinginstance;
    }

    // see if this is truly json or some error
    public static function is_json($string)
    {
        if (!$string) {
            return false;
        }
        if (empty($string)) {
            return false;
        }
        json_decode($string);
        return (json_last_error() == JSON_ERROR_NONE);
    }

    public static function fetch_options_steps()
    {
        $ret = [
            constants::M_STEP_NONE => get_string('step_none', constants::M_COMPONENT),
            constants::M_STEP_RECORD => get_string('step_record', constants::M_COMPONENT),
            constants::M_STEP_TRANSCRIBE => get_string('step_transcribe', constants::M_COMPONENT),
            constants::M_STEP_MODEL => get_string('step_model', constants::M_COMPONENT)
        ];
        return $ret;
    }

    public static function fetch_options_sequences()
    {
        $ret = [];
        // $ret[constants::M_SEQ_PRTM] = get_string('seq_PRTM',constants::M_COMPONENT);
        $ret[constants::M_SEQ_PRM] = get_string('seq_PRM', constants::M_COMPONENT);
        $ret[constants::M_SEQ_PTRM] = get_string('seq_PTRM', constants::M_COMPONENT);
        $ret[constants::M_SEQ_PTM] = get_string('seq_PTM', constants::M_COMPONENT);
        $ret[constants::M_SEQ_RM] = get_string('seq_RM', constants::M_COMPONENT);
        // $ret[constants::M_SEQ_PRMT]=get_string('seq_PRMT',constants::M_COMPONENT);
        return $ret;
    }
    public static function fetch_step_no($moduleinstance, $type)
    {
        $steps = [1, 2, 3, 4, 5];
        foreach ($steps as $step) {
            if ($moduleinstance->{'step' . $step} == $type) {
                return $step;
            }
        }
        return false;
    }

    public static function get_tts_voices($langcode = 'en-US', $showall = true)
    {
        $alllang = [
            constants::M_LANG_ARAE => ['Hala' => 'Hala', 'Zayd' => 'Zayd'],
            constants::M_LANG_ARSA => ['Zeina' => 'Zeina', 'ar-XA-Wavenet-B' => 'Amir_g', 'ar-XA-Wavenet-A' => 'Salma_g'],
            constants::M_LANG_BGBG => ['bg-BG-Standard-A' => 'Mila_g'], // nikolai
            constants::M_LANG_HRHR => ['hr-HR-Whisper-alloy' => 'Marko', 'hr-HR-Whisper-shimmer' => 'Ivana'],
            constants::M_LANG_CSCZ => ['cs-CZ-Wavenet-A' => 'Zuzana_g', 'cs-CZ-Standard-A' => 'Karolina_g'],
            constants::M_LANG_ZHCN => ['Zhiyu' => 'Zhiyu'],
            constants::M_LANG_DADK => ["Naja" => "Naja", "Mads" => "Mads"],
            constants::M_LANG_NLNL => ["Ruben" => "Ruben", "Lotte" => "Lotte", "Laura" => "Laura"],
            constants::M_LANG_NLBE => ["nl-BE-Wavenet-B" => "Marc_g", "nl-BE-Wavenet-A" => "Marie_g"],
                // constants::M_LANG_DECH => [],
            constants::M_LANG_ENUS => [
                'Joey' => 'Joey',
                'Justin' => 'Justin',
                'Kevin' => 'Kevin',
                'Matthew' => 'Matthew',
                'Ivy' => 'Ivy',
                'Joanna' => 'Joanna',
                'Kendra' => 'Kendra',
                'Kimberly' => 'Kimberly',
                'Salli' => 'Salli',
                'en-US-Whisper-alloy' => 'Ricky',
                'en-US-Whisper-onyx' => 'Ed',
                'en-US-Whisper-nova' => 'Tiffany',
                'en-US-Whisper-shimmer' => 'Tammy'
            ],
            constants::M_LANG_ENGB => ['Brian' => 'Brian', 'Amy' => 'Amy', 'Emma' => 'Emma'],
            constants::M_LANG_ENAU => ['Russell' => 'Russell', 'Nicole' => 'Nicole', 'Olivia' => 'Olivia'],
            constants::M_LANG_ENNZ => ['Aria' => 'Aria'],
            constants::M_LANG_ENZA => ['Ayanda' => 'Ayanda'],
            constants::M_LANG_ENIN => ['Aditi' => 'Aditi', 'Raveena' => 'Raveena', 'Kajal' => 'Kajal'],
                // constants::M_LANG_ENIE => [],
            constants::M_LANG_ENWL => ["Geraint" => "Geraint"],
                // constants::M_LANG_ENAB => [],

            constants::M_LANG_FILPH => ['fil-PH-Wavenet-A' => 'Darna_g', 'fil-PH-Wavenet-B' => 'Reyna_g', 'fil-PH-Wavenet-C' => 'Bayani_g', 'fil-PH-Wavenet-D' => 'Ernesto_g'],
            constants::M_LANG_FIFI => ['Suvi' => 'Suvi', 'fi-FI-Wavenet-A' => 'Kaarina_g'],
                // constants::M_LANG_FAIR => [],
            constants::M_LANG_FRCA => ['Chantal' => 'Chantal', 'Gabrielle' => 'Gabrielle', 'Liam' => 'Liam'],
            constants::M_LANG_ELGR => ['el-GR-Wavenet-A' => 'Sophia_g', 'el-GR-Standard-A' => 'Isabella_g'],
            constants::M_LANG_FRFR => ['Mathieu' => 'Mathieu', 'Celine' => 'Celine', 'Lea' => 'Lea'],
            constants::M_LANG_DEDE => ['Hans' => 'Hans', 'Marlene' => 'Marlene', 'Vicki' => 'Vicki', 'Daniel' => 'Daniel'],
            constants::M_LANG_DEAT => ['Hannah' => 'Hannah'],
            constants::M_LANG_HEIL => ['he-IL-Wavenet-A' => 'Sarah_g', 'he-IL-Wavenet-B' => 'Noah_g'],
            constants::M_LANG_HIIN => ["Aditi" => "Aditi"],
            constants::M_LANG_HUHU => ['hu-HU-Wavenet-A' => 'Eszter_g'],
            constants::M_LANG_ISIS => ['Dora' => 'Dora', 'Karl' => 'Karl'],
            constants::M_LANG_IDID => ['id-ID-Wavenet-A' => 'Guntur_g', 'id-ID-Wavenet-B' => 'Bhoomik_g'],
            constants::M_LANG_ITIT => ['Carla' => 'Carla', 'Bianca' => 'Bianca', 'Giorgio' => 'Giorgio'],
            constants::M_LANG_JAJP => ['Takumi' => 'Takumi', 'Mizuki' => 'Mizuki', 'Kazuha' => 'Kazuha', 'Tomoko' => 'Tomoko'],
            constants::M_LANG_KOKR => ['Seoyeon' => 'Seoyeon'],
            constants::M_LANG_LVLV => ['lv-LV-Standard-A' => 'Janis_g'],
            constants::M_LANG_LTLT => ['lt-LT-Standard-A' => 'Matas_g'],
            constants::M_LANG_MKMK => ['mk-MK-Whisper-alloy' => 'Trajko', 'mk-MK-Whisper-shimmer' => 'Marija'],
            constants::M_LANG_MSMY => ['ms-MY-Whisper-alloy' => 'Afsah', 'ms-MY-Whisper-shimmer' => 'Siti'],
            constants::M_LANG_MINZ => ['mi-NZ-Whisper-alloy' => 'Tane', 'mi-NZ-Whisper-shimmer' => 'Aroha'],
            constants::M_LANG_NONO => ['Liv' => 'Liv', 'Ida' => 'Ida', 'nb-NO-Wavenet-B' => 'Lars_g', 'nb-NO-Wavenet-A' => 'Hedda_g', 'nb-NO-Wavenet-D' => 'Anders_g'],
            constants::M_LANG_PLPL => ['Ewa' => 'Ewa', 'Maja' => 'Maja', 'Jacek' => 'Jacek', 'Jan' => 'Jan'],
            constants::M_LANG_PTBR => ['Ricardo' => 'Ricardo', 'Vitoria' => 'Vitoria', 'Camila' => 'Camila'],
            constants::M_LANG_PTPT => ["Ines" => "Ines", 'Cristiano' => 'Cristiano'],
            constants::M_LANG_RORO => ['Carmen' => 'Carmen', 'ro-RO-Wavenet-A' => 'Sorina_g'],
            constants::M_LANG_RURU => ["Tatyana" => "Tatyana", "Maxim" => "Maxim"],
            constants::M_LANG_ESUS => ['Miguel' => 'Miguel', 'Penelope' => 'Penelope', 'Lupe' => 'Lupe'],
            constants::M_LANG_ESES => ['Enrique' => 'Enrique', 'Conchita' => 'Conchita', 'Lucia' => 'Lucia'],
            constants::M_LANG_SVSE => ['Astrid' => 'Astrid', 'Elin' => 'Elin'],
            constants::M_LANG_SKSK => ['sk-SK-Wavenet-A' => 'Laura_g', 'sk-SK-Standard-A' => 'Natalia_g'],
            constants::M_LANG_SLSI => ['sl-SI-Whisper-alloy' => 'Vid', 'sl-SI-Whisper-shimmer' => 'Pia'],
            constants::M_LANG_SRRS => ['sr-RS-Standard-A' => 'Milena_g'],
            constants::M_LANG_TAIN => ['ta-IN-Wavenet-A' => 'Dyuthi_g', 'ta-IN-Wavenet-B' => 'Bhoomik_g'],
            constants::M_LANG_TEIN => ['te-IN-Standard-A' => 'Anandi_g', 'te-IN-Standard-B' => 'Kai_g'],
            constants::M_LANG_TRTR => ['Filiz' => 'Filiz'],
            constants::M_LANG_UKUA => ['uk-UA-Wavenet-A' => 'Katya_g'],
            constants::M_LANG_VIVN => ['vi-VN-Wavenet-A' => 'Huyen_g', 'vi-VN-Wavenet-B' => 'Duy_g'],
        ];
        if (array_key_exists($langcode, $alllang) && !$showall) {
            return $alllang[$langcode];
        } else if ($showall) {
            $usearray = [];

            // add current language first
            foreach ($alllang[$langcode] as $v => $thevoice) {
                $usearray[$v] = get_string(strtolower($langcode), constants::M_COMPONENT) . ': ' . $thevoice;
            }
            // then all the rest
            foreach ($alllang as $lang => $voices) {
                if ($lang == $langcode) {
                    continue;
                }
                foreach ($voices as $v => $thevoice) {
                    $usearray[$v] = get_string(strtolower($lang), constants::M_COMPONENT) . ': ' . $thevoice;
                }
            }
            return $usearray;
        } else {
            return $alllang[constants::M_LANG_ENUS];
        }
    }

    /**
     * The html part of the recorder (js is in the fetch_activity_amd)
     * PARAM $media one of audio, video
     * PARAM $recordertype something like "upload" or "fresh" or "bmr"
     */
    public static function fetch_recorder_data($cm, $moduleinstance, $media, $token)
    {
        global $CFG, $USER;

        $config = get_config(constants::M_COMPONENT);
        $rec = new \stdClass();

        $rec->timelimit = $moduleinstance->maxconvlength * 60;
        $rec->cloudpoodllurl = self::get_cloud_poodll_server();
        $rec->recorderskin = $moduleinstance->recorderskin;
        $rec->recordertype = $moduleinstance->recordertype;

        $rec->widgetid = \html_writer::random_id(constants::M_WIDGETID);

        switch ($moduleinstance->transcriber) {
            case constants::TRANSCRIBER_OPEN:
            case constants::TRANSCRIBER_NONE:
            default:
                $cantranscribe = self::can_transcribe($moduleinstance);
                $rec->transcribe = $cantranscribe ? $moduleinstance->transcriber : "0";
                $rec->subtitle = $rec->transcribe;
                $rec->speechevents = "0";
        }

        // get width and height
        // set width and height
        switch ($rec->recordertype) {
            case constants::REC_AUDIO:
                // fresh
                if ($rec->recorderskin == constants::SKIN_FRESH) {
                    $rec->width = "400";
                    $rec->height = "300";

                } else if ($rec->recorderskin == constants::SKIN_PLAIN) {
                    $rec->width = "360";
                    $rec->height = "190";

                } else if ($rec->recorderskin == constants::SKIN_UPLOAD) {
                    $rec->width = "360";
                    $rec->height = "150";
                } else if ($rec->recorderskin == constants::SKIN_SOLO) {
                    $rec->width = "330";
                    $rec->height = "250";

                    // bmr 123 once standard
                } else {
                    $rec->width = "360";
                    $rec->height = "240";
                }
                $rec->iframeclass = constants::CLASS_AUDIOREC_IFRAME;
                break;
            case constants::REC_VIDEO:
            default:
                // bmr 123 once
                if ($rec->recorderskin == constants::SKIN_BMR) {
                    $rec->width = "360";
                    $rec->height = "450";
                } else if ($rec->recorderskin == constants::SKIN_123) {
                    $rec->width = "450";// "360";
                    $rec->height = "550";// "410";
                } else if ($rec->recorderskin == constants::SKIN_ONCE) {
                    $rec->width = "350";
                    $rec->height = "290";
                } else if ($rec->recorderskin == constants::SKIN_UPLOAD) {
                    $rec->width = "350";
                    $rec->height = "310";
                    // standard
                } else {
                    $rec->width = "360";
                    $rec->height = "410";
                }
                $rec->iframeclass = constants::CLASS_VIDEOREC_IFRAME;
        }

        // we encode any hints
        $hints = new \stdClass();
        // pass localposturl as hint, but if its permanent we will add it as a top level param
        if ($config->enablelocalpost) {
            $hints->localposturl = $CFG->wwwroot . '/' . constants::M_URL . '/poodlllocalpost.php';
        }
        $rec->hints = base64_encode(json_encode($hints));
        $rec->id = constants::M_RECORDERID;
        $rec->parent = $CFG->wwwroot;
        $rec->owner = hash('md5', $USER->username);
        if ($config->enablelocalpost) {
            $rec->localloading = 'always';
            $rec->localposturl = $CFG->wwwroot . '/' . constants::M_URL . '/poodlllocalpost.php';
        } else {
            $rec->localloading = 'auto';
        }
        $rec->localloader = constants::M_URL . '/poodlllocalloader.php';
        $rec->media = $media;
        $rec->appid = constants::M_COMPONENT;
        $rec->updatecontrol = constants::M_WIDGETID . constants::RECORDINGURLFIELD;
        $rec->transcode = "1";
        $rec->language = $moduleinstance->ttslanguage;
        $rec->expiredays = $moduleinstance->expiredays;
        $rec->region = $moduleinstance->region;
        $rec->fallback = 'warning';
        $rec->token = $token;

        // here we set up any info we need to pass into javascript
        // importantly we tell it the div id of the recorder
        // $recopts =Array();
        // $recopts['recorderid']=$rec->widgetid;

        $rec->transcriber = $moduleinstance->transcriber;
        $rec->expiretime = 300;// max expire time is 300 seconds
        $rec->cmid = $cm->id;

        // these need to be returned and echo'ed to the page
        return $rec;
    }

    // fetch slightly slower version of speech
    public static function fetch_speech_ssml($text, $ttsspeed)
    {

        switch ($ttsspeed) {
            case constants::TTSSPEED_SLOW:
                $speed = 'slow';
                break;
            case constants::TTSSPEED_XSLOW:
                $speed = 'x-slow';
                break;
            case constants::TTSSPEED_MEDIUM:
            default:
                $speed = 'medium';
        }

        // deal with SSML reserved characters
        $text = str_replace('&', '&amp;', $text);
        $text = str_replace("'", '&apos;', $text);
        $text = str_replace('"', '&quot;', $text);
        $text = str_replace('<', '&lt;', $text);
        $text = str_replace('>', '&gt;', $text);

        $speedtemplate = '<speak><break time="1000ms"></break><prosody rate="@@speed@@">@@text@@</prosody></speak>';
        $speedtemplate = str_replace('@@text@@', $text, $speedtemplate);
        $speedtemplate = str_replace('@@speed@@', $speed, $speedtemplate);

        return $speedtemplate;
    }


    // fetch the MP3 URL of the text we want read aloud
    public static function fetch_polly_url($token, $region, $speaktext, $texttype, $voice)
    {
        global $USER;

        // The REST API we are calling
        $functionname = 'local_cpapi_fetch_polly_url';

        // log.debug(params);
        $params = [];
        $params['wstoken'] = $token;
        $params['wsfunction'] = $functionname;
        $params['moodlewsrestformat'] = 'json';
        $params['text'] = urlencode($speaktext);
        $params['texttype'] = $texttype;
        $params['voice'] = $voice;
        $params['appid'] = constants::M_COMPONENT;
        $params['owner'] = hash('md5', $USER->username);
        $params['region'] = $region;
        $params['engine'] = self::can_speak_neural($voice, $region) ? 'neural' : 'standard';
        $serverurl = self::get_cloud_poodll_server() . '/webservice/rest/server.php';
        $response = self::curl_fetch($serverurl, $params);
        if (!self::is_json($response)) {
            return false;
        }
        $payloadobject = json_decode($response);

        // returnCode > 0  indicates an error
        if (!isset($payloadobject->returnCode) || $payloadobject->returnCode > 0) {
            return false;
            // if all good, then lets do the embed
        } else if ($payloadobject->returnCode === 0) {
            $pollyurl = $payloadobject->returnMessage;
            return $pollyurl;
        } else {
            return false;
        }
    }

    // can speak neural?
    public static function can_speak_neural($voice, $region)
    {
        // check if the region is supported
        switch ($region) {
            case "useast1":
            case "tokyo":
            case "sydney":
            case "dublin":
            case "ottawa":
            case "frankfurt":
            case "london":
            case "singapore":
            case "capetown":
                // ok
                break;
            default:
                return false;
        }

        // check if the voice is supported
        if (in_array($voice, constants::M_NEURALVOICES)) {
            return true;
        } else {
            return false;
        }
    }

    public static function process_modelanswer_stats($moduleinstance)
    {
        if (empty($moduleinstance->modelanswer)) {
            return $moduleinstance;
        }
        $siteconfig = get_config(constants::M_COMPONENT);
        $token = self::fetch_token($siteconfig->apiuser, $siteconfig->apisecret);
        // The form data carries the course module, for the Moodle AI action register.
        $contextid = null;
        if (!empty($moduleinstance->coursemodule)) {
            $context = \context_module::instance($moduleinstance->coursemodule, IGNORE_MISSING);
            $contextid = $context ? $context->id : null;
        }
        $textanalyser = new textanalyser(
            $token,
            $moduleinstance->modelanswer,
            $moduleinstance->region,
            $moduleinstance->ttslanguage,
            false,
            false,
            false,
            $contextid
        );
        $embedding = $textanalyser->fetch_embedding();
        $ideacount = $textanalyser->fetch_idea_count();
        if ($embedding) {
            // the modelanswer field was originally modeltts, so the field name is out of date.
            // TO DO: change it
            $moduleinstance->modelttsembedding = $embedding;
        }
        if ($ideacount) {
            // the modelanswer field was originally modeltts, so the field name is out of date.
            // TO DO: change it
            $moduleinstance->modelttsideacount = $ideacount;
        }
        return $moduleinstance;
    }

    public static function sequence_to_steps($moduleinstance)
    {
        switch ($moduleinstance->activitysteps) {

            case constants::M_SEQ_PTRM:
                $moduleinstance->step1 = constants::M_STEP_PREPARE;
                $moduleinstance->step2 = constants::M_STEP_TRANSCRIBE;
                $moduleinstance->step3 = constants::M_STEP_RECORD;
                $moduleinstance->step4 = constants::M_STEP_MODEL;
                $moduleinstance->step5 = constants::M_STEP_NONE;
                break;
            case constants::M_SEQ_PRMT:
                $moduleinstance->step1 = constants::M_STEP_PREPARE;
                $moduleinstance->step2 = constants::M_STEP_RECORD;
                $moduleinstance->step3 = constants::M_STEP_MODEL;
                $moduleinstance->step4 = constants::M_STEP_TRANSCRIBE;
                $moduleinstance->step5 = constants::M_STEP_NONE;
                break;
            case constants::M_SEQ_PTM:
                $moduleinstance->step1 = constants::M_STEP_PREPARE;
                $moduleinstance->step2 = constants::M_STEP_TRANSCRIBE;
                $moduleinstance->step3 = constants::M_STEP_MODEL;
                $moduleinstance->step4 = constants::M_STEP_NONE;
                $moduleinstance->step5 = constants::M_STEP_NONE;
                break;
            case constants::M_SEQ_PRTM:
                $moduleinstance->step1 = constants::M_STEP_PREPARE;
                $moduleinstance->step2 = constants::M_STEP_RECORD;
                $moduleinstance->step3 = constants::M_STEP_TRANSCRIBE;
                $moduleinstance->step4 = constants::M_STEP_MODEL;
                $moduleinstance->step5 = constants::M_STEP_NONE;
                break;
            case constants::M_SEQ_RM:
                $moduleinstance->step1 = constants::M_STEP_RECORD;
                $moduleinstance->step2 = constants::M_STEP_MODEL;
                $moduleinstance->step3 = constants::M_STEP_NONE;
                $moduleinstance->step4 = constants::M_STEP_NONE;
                $moduleinstance->step5 = constants::M_STEP_NONE;
                break;
            case constants::M_SEQ_PRM:
            default:
                $moduleinstance->step1 = constants::M_STEP_PREPARE;
                $moduleinstance->step2 = constants::M_STEP_RECORD;
                $moduleinstance->step3 = constants::M_STEP_MODEL;
                $moduleinstance->step4 = constants::M_STEP_NONE;
                $moduleinstance->step5 = constants::M_STEP_NONE;
                break;
        }
        unset($moduleinstance->activitysteps);
        return $moduleinstance;
    }

    public static function steps_to_sequence($moduleinstance)
    {
        // this just uses function sequence_to_steps to figure out the sequence (activitysteps)
        $sequences = [constants::M_SEQ_PRM, constants::M_SEQ_PTRM, constants::M_SEQ_PRMT, constants::M_SEQ_PRTM, constants::M_SEQ_PTM, constants::M_SEQ_RM];
        foreach ($sequences as $sequence) {
            $fakemodule = new \stdClass();
            $fakemodule->activitysteps = $sequence;
            $fakemodule = self::sequence_to_steps($fakemodule);
            if (
                $fakemodule->step1 == $moduleinstance->step1
                && $fakemodule->step2 == $moduleinstance->step2
                && $fakemodule->step3 == $moduleinstance->step3
                && $fakemodule->step4 == $moduleinstance->step4
                && $fakemodule->step5 == $moduleinstance->step5
            ) {
                $moduleinstance->activitysteps = $sequence;
                return $moduleinstance;
            }
        }
        // if we got here just default to PRM
        $moduleinstance->activitysteps = constants::M_SEQ_PRM;
        return $moduleinstance;
    }

    public static function add_mform_elements($mform, $context, $setuptab = false)
    {
        global $CFG, $PAGE;
        $config = get_config(constants::M_COMPONENT);
        $dateoptions = ['optional' => true];
        // if this is setup tab we need to add a field to tell it the id of the activity
        if ($setuptab) {
            $mform->addElement('hidden', 'n');
            $mform->setType('n', PARAM_INT);
        }

        // -------------------------------------------------------------------------------
        // Adding the "general" fieldset, where all the common settings are showed
        $mform->addElement('header', 'general', get_string('general', 'form'));

        // Adding the standard "name" field
        $mform->addElement('text', 'name', get_string('soloname', constants::M_COMPONENT), ['size' => '64']);
        if (!empty($CFG->formatstringstriptags)) {
            $mform->setType('name', PARAM_TEXT);
        } else {
            $mform->setType('name', PARAM_CLEAN);
        }
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $mform->addHelpButton('name', 'soloname', constants::M_COMPONENT);

        // Adding the standard "intro" and "introformat" fields
        // we do not support this in tabs
        if (!$setuptab) {
            $label = get_string('moduleintro');
            $mform->addElement('editor', 'introeditor', $label, ['rows' => 10], [
                'maxfiles' => EDITOR_UNLIMITED_FILES,
                'noclean' => true,
                'context' => $context,
                'subdirs' => true
            ]);
            $mform->setType('introeditor', PARAM_RAW); // no XSS prevention here, users must be trusted
            $mform->addElement('advcheckbox', 'showdescription', get_string('showdescription'));
            $mform->addHelpButton('showdescription', 'showdescription');
        }

        // Speaking topic text
        $mform->addElement('textarea', 'speakingtopic', get_string('speakingtopic', constants::M_COMPONENT, '1'), ['rows' => '3', 'cols' => '80']);
        $mform->setType('speakingtopic', PARAM_TEXT);
        $mform->addHelpButton('speakingtopic', 'speakingtopic', constants::M_MODNAME);
        // $mform->addRule('speakingtopic', get_string('required'), 'required', null, 'client');

        // add tips field
        $edoptions = solo_editor_no_files_options($context);
        $opts = ['rows' => '2', 'columns' => '80'];
        $mform->addElement('editor', 'tips_editor', get_string('tips', constants::M_COMPONENT), $opts, $edoptions);
        $mform->setDefault('tips_editor', ['text' => $config->speakingtips, 'format' => FORMAT_HTML]);
        $mform->setType('tips_editor', PARAM_RAW);

        // Sequence of activities
        $options = self::fetch_options_sequences();
        $mform->addElement('select', 'activitysteps', get_string('activitysteps', constants::M_COMPONENT), $options, []);
        $mform->setDefault('activitysteps', constants::M_SEQ_PRM);

        // Disable copy pasting on transcribe text box
        $mform->addElement('selectyesno', 'nopasting', get_string('nopasting', constants::M_MODNAME));
        $mform->disabledIf('nopasting', 'activitysteps', 'neq', constants::M_SEQ_PTRM);
        $mform->setType('nopasting', PARAM_INT);
        $mform->setDefault('nopasting', 0);
        $mform->addHelpButton('nopasting', 'nopasting', constants::M_MODNAME);

        // Enable multiple attempts (or not)
        $mform->addElement('advcheckbox', 'multiattempts', get_string('multiattempts', constants::M_COMPONENT), get_string('multiattempts_details', constants::M_COMPONENT));
        $mform->setDefault('multipleattempts', $config->multipleattempts);

        // allow post attempt edit
        $mform->addElement('hidden', 'postattemptedit');
        $mform->setDefault('postattemptedit', false);
        $mform->setType('postattemptedit', PARAM_BOOL);

        // Preload automatic transcript
        $mform->addElement('hidden', 'preloadtranscript', 1);
        $mform->setType('preloadtranscript', PARAM_BOOL);
        /*
        $mform->addElement('selectyesno', 'preloadtranscript', get_string('preloadtranscript', constants::M_MODNAME));
        $mform->setType('preloadtranscript', PARAM_INT);
        $mform->setDefault('preloadtranscript',1);
        $mform->addHelpButton('preloadtranscript', 'preloadtranscript', constants::M_MODNAME);
        */

        // display media options for speaking prompt
        // --------------------------------------------------------
        self::prepare_content_toggle('topic', $mform, $context);
        // --------------------------------------------------------

        $name = 'activityopenscloses';
        $label = get_string($name, constants::M_COMPONENT);
        $mform->addElement('header', $name, $label);
        $mform->setExpanded($name, false);
        // -----------------------------------------------------------------------------

        $name = 'viewstart';
        $label = get_string($name, constants::M_COMPONENT);
        $mform->addElement('date_time_selector', $name, $label, $dateoptions);
        $mform->addHelpButton($name, $name, constants::M_COMPONENT);

        $name = 'viewend';
        $label = get_string($name, constants::M_COMPONENT);
        $mform->addElement('date_time_selector', $name, $label, $dateoptions);
        $mform->addHelpButton($name, $name, constants::M_COMPONENT);

        $name = 'resultsdisplay';
        $label = get_string($name, constants::M_COMPONENT);
        $mform->addElement('header', $name, $label);
        $mform->setExpanded($name, false);
        // -----------------------------------------------------------------------------

        $name = 'leveltypes';
        $label = get_string($name, constants::M_COMPONENT);
        $leveltypes = [];
        $leveltypes[] =& $mform->createElement('advcheckbox', 'showcefrlevel', get_string('showcefrlevel', constants::M_COMPONENT), '');
        $leveltypes[] =& $mform->createElement('advcheckbox', 'showieltslevel', get_string('showieltslevel', constants::M_COMPONENT), '');
        $leveltypes[] =& $mform->createElement('advcheckbox', 'showtoefllevel', get_string('showtoefllevel', constants::M_COMPONENT), '');
        $leveltypes[] =& $mform->createElement('advcheckbox', 'showgenericlevel', get_string('showgenericlevel', constants::M_COMPONENT), '');
        $mform->addGroup($leveltypes, $name, get_string($name, constants::M_COMPONENT), [' '], false);

        // We assume they want to use some media
        $mform->setDefault('showcefrlevel', 1);
        $mform->addHelpButton($name, $name, constants::M_COMPONENT);

        $name = 'starrating';
        $options = self::get_starrating_options();
        $label = get_string($name, constants::M_COMPONENT);
        $mform->addElement('select', $name, $label, $options, []);
        $mform->addHelpButton($name, $name, constants::M_COMPONENT);

        // Speaking Targets
        $mform->addElement('header', 'speakingtargetsheader', get_string('speakingtargetsheader', constants::M_COMPONENT));

        // time limits
        $options = self::get_conversationlength_options();
        // the size attribute doesn't work because the attributes are applied on the div container holding the select
        $mform->addElement('select', 'convlength', get_string('convlength', constants::M_COMPONENT), $options, []);
        $mform->setDefault('convlength', constants::DEF_CONVLENGTH);

        // the size attribute doesn't work because the attributes are applied on the div container holding the select
        $mform->addElement('select', 'maxconvlength', get_string('maxconvlength', constants::M_COMPONENT), $options, []);
        $mform->setDefault('maxconvlength', constants::DEF_CONVLENGTH);

        // targetwords
        $mform->addElement('static', 'targetwordsexplanation', '', get_string('targetwordsexplanation', constants::M_COMPONENT));
        $mform->addElement('textarea', 'targetwords', get_string('topictargetwords', constants::M_COMPONENT), 'wrap="virtual" rows="5" cols="50"');
        $mform->setType('targetwords', PARAM_TEXT);
        // $mform->addRule('targetwords', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('targetwords', 'targetwords', constants::M_MODNAME);

        // Total words goal
        $mform->addElement('text', 'gradewordgoal', get_string('gradewordgoal', constants::M_COMPONENT), ['size' => 20]);
        $mform->setType('gradewordgoal', PARAM_INT);
        $mform->setDefault('gradewordgoal', 60);
        $mform->addHelpButton('gradewordgoal', 'gradewordgoal', constants::M_MODNAME);

        // Enable Grammar Suggestions
        $mform->addElement('hidden', 'enablesuggestions', 1);
        $mform->setType('enablesuggestions', PARAM_BOOL);
        /*
        $mform->addElement('selectyesno', 'enablesuggestions', get_string('enablesuggestions', constants::M_MODNAME));
        $mform->setType('enablesuggestions', PARAM_INT);
        $mform->setDefault('enablesuggestions',1);
        $mform->addHelpButton('enablesuggestions', 'enablesuggestions', constants::M_MODNAME);
        */

        // Grammar options
        $mform->addElement('hidden', 'showgrammar', 0);
        $mform->setType('showgrammar', PARAM_BOOL);
        /*
        $grammaroptions = \mod_solo\utils::get_show_options();
        $mform->addElement('select', 'showgrammar', get_string('showgrammar', constants::M_COMPONENT), $grammaroptions);
        $mform->setDefault('showgrammar',$config->showgrammar);
        */

        // Spelling options
        $mform->addElement('hidden', 'showspelling', 0);
        $mform->setType('showspelling', PARAM_BOOL);
        /*
        $spellingoptions = \mod_solo\utils::get_show_options();
        $mform->addElement('select', 'showspelling', get_string('showspelling', constants::M_COMPONENT), $spellingoptions);
        $mform->setDefault('showspelling',$config->showspelling);
        */

        // TTS on pre-audio transcribe
        $mform->addElement('hidden', 'enabletts', 0);
        $mform->setType('enabletts', PARAM_BOOL);
        /*
        $mform->addElement('selectyesno', 'enabletts', get_string('enabletts', constants::M_MODNAME));
        $mform->setType('enabletts', PARAM_INT);
        $mform->setDefault('enabletts',1);
        $mform->addHelpButton('enabletts', 'enabletts', constants::M_MODNAME);
        */

        // Model Answer
        $mform->addElement('header', 'modelanswerheader', get_string('modelanswerheader', constants::M_COMPONENT));
        $mform->addElement('static', 'modelanswerinstructions', '', "<div>" . get_string('modelanswerinstructions', constants::M_COMPONENT) . "</div>");
        $mform->addElement('textarea', 'modelanswer', get_string('modelanswer', constants::M_COMPONENT), ['wrap' => 'virtual', 'style' => 'width: 100%;']);
        $mform->setType('modelanswer', PARAM_RAW);
        $mform->addHelpButton('modelanswer', 'modelanswer', constants::M_MODNAME);
        self::prepare_content_toggle('model', $mform, $context);

        // Language and Recording
        $mform->addElement('header', 'languageandrecordingheader', get_string('languageandrecordingheader', constants::M_COMPONENT));

        $options = self::get_recorders_options();
        $mform->addElement('select', 'recordertype', get_string('recordertype', constants::M_COMPONENT), $options, []);
        $mform->setDefault('recordertype', constants::REC_AUDIO);

        $options = self::get_skin_options();
        $mform->addElement('select', 'recorderskin', get_string('recorderskin', constants::M_COMPONENT), $options, []);
        $mform->setDefault('recorderskin', constants::SKIN_SOLO);

        // In page streaming recorder. Where the activity cannot stream (see can_stream_record) it keeps the recorder
        // above, so the recorder style still matters and is left enabled.
        $streamingrecordoptions = self::fetch_options_streamingrecord();
        $streamingrecordlabel = get_string('streamingrecord', constants::M_COMPONENT);
        $mform->addElement('select', 'streamingrecord', $streamingrecordlabel, $streamingrecordoptions);
        $mform->setType('streamingrecord', PARAM_INT);
        $mform->setDefault('streamingrecord', isset($config->streamingrecord_default)
            ? $config->streamingrecord_default : constants::STREAMINGRECORD_OFF);
        $mform->addHelpButton('streamingrecord', 'streamingrecord', constants::M_COMPONENT);
        $mform->disabledIf('streamingrecord', 'recordertype', 'eq', constants::REC_VIDEO);
        $mform->disabledIf('streamingrecord', 'activitysteps', 'eq', constants::M_SEQ_PTM);

        // Enable Manual Transcription [lets force this ]
        $mform->addElement('hidden', 'enabletranscription', 1);
        $mform->setType('enabletranscription', PARAM_BOOL);
        // $mform->addElement('advcheckbox', 'enabletranscription', get_string('enabletranscription', constants::M_COMPONENT), get_string('enabletranscription_details', constants::M_COMPONENT));
        // $mform->setDefault('enabletranscription',$config->enabletranscription);

        // Enable AI
        // Enable AI [lets force this ]
        $mform->addElement('hidden', 'enableai', 1);
        $mform->setType('enableai', PARAM_BOOL);
        // $mform->addElement('advcheckbox', 'enableai', get_string('enableai', constants::M_COMPONENT), get_string('enableai_details', constants::M_COMPONENT));
        // $mform->setDefault('enableai',$config->enableai);

        // tts options
        $langoptions = self::get_lang_options();
        $mform->addElement('select', 'ttslanguage', get_string('ttslanguage', constants::M_COMPONENT), $langoptions);
        $mform->setDefault('ttslanguage', $config->ttslanguage);

        // transcriber options
        $name = 'transcriber';
        $label = get_string($name, constants::M_COMPONENT);
        $options = self::fetch_options_transcribers();
        $mform->addElement('select', $name, $label, $options);
        $mform->setDefault($name, constants::TRANSCRIBER_OPEN);// $config->{$name});

        // region
        $regionoptions = self::get_region_options();
        $mform->addElement('select', 'region', get_string('region', constants::M_COMPONENT), $regionoptions);
        $mform->setDefault('region', $config->awsregion);

        // expiredays
        $expiredaysoptions = self::get_expiredays_options();
        $mform->addElement('select', 'expiredays', get_string('expiredays', constants::M_COMPONENT), $expiredaysoptions);
        $mform->setDefault('expiredays', $config->expiredays);

        // Attempts and autograding
        $mform->addElement('header', 'autogradingheader', get_string('autogradingheader', constants::M_COMPONENT));

        // $mform->addElement('advcheckbox', 'postattemptedit', get_string('postattemptedit', constants::M_COMPONENT), get_string('postattemptedit_details', constants::M_COMPONENT));
        // $mform->setDefault('postattemptedit',false);

        // To auto grade or not to autograde
        $mform->addElement('hidden', 'enableautograde', 1);
        $mform->setType('enableautograde', PARAM_BOOL);
        // $mform->addElement('advcheckbox', 'enableautograde', get_string('enableautograde', constants::M_COMPONENT), get_string('enableautograde_details', constants::M_COMPONENT));
        // $mform->setDefault('enableautograde',$config->enableautograde);

        // auto grading options
        $wordcountoptions = self::get_word_count_options(); // unique word total ;all word total
        $startgradeoptions = self::get_grade_element_options(); // 0-100
        $bonusgradeoptions = self::fetch_bonus_grade_options(); // targetwordspoken=+3;bigword=+3
        $ratiogradeoptions = self::fetch_ratio_grade_options(); // accuracy (aka speaking clarity)
        $aigradeoptions = self::fetch_ai_grade_options(); // aigrade or ---
        $relevanceoptions = self::fetch_relevance_options(); // relevance_model or relevance_question or ---
        $pointsper = get_string("ag_pointsper", constants::M_COMPONENT);
        $overtargetwords = get_string("ag_overgradewordgoal", constants::M_COMPONENT);

        // auto grading base elements (word count)
        $aggroup1 = [];
        $aggroup1[] =& $mform->createElement('static', 'stext0', '', get_string('gradeequals', constants::M_COMPONENT) . '( ');
        $aggroup1[] =& $mform->createElement('select', 'gradewordcount', '', $wordcountoptions);
        $aggroup1[] =& $mform->createElement('static', 'statictext00', '', $overtargetwords);
        $aggroup1[] =& $mform->createElement('select', 'gradebasescore', '', $startgradeoptions);
        $aggroup1[] =& $mform->createElement('static', 'stext1', '', '%');
        $mform->setDefault('gradewordcount', 'totalwords');
        $mform->setDefault('gradebasescore', 100);
        $mform->addGroup($aggroup1, 'aggroup', get_string('aggroup', constants::M_COMPONENT), '', false);
        $mform->addHelpButton('aggroup', 'aggroup', constants::M_MODNAME);

        // ai grade
        $aggroup2 = [];
        $aggroup2[] =& $mform->createElement('static', 'stext2', '', ' x &nbsp;');
        $aggroup2[] =& $mform->createElement('select', 'aigradeitem', '', $aigradeoptions);
        $mform->setDefault('aigradeitem', constants::AIGRADE_USE);
        $aggroup2[] =& $mform->createElement('static', 'stext11', '', '%  x &nbsp;');

        // relevance item
        $aggroup2[] =& $mform->createElement('select', 'relevancegrade', '', $relevanceoptions);
        $mform->setDefault('relevancegrade', constants::RELEVANCE_QUESTION);
        $aggroup2[] =& $mform->createElement('static', 'stext11', '', '%');
        $mform->addGroup($aggroup2, 'aigroup2', '', '', false);

        // grade ratio (AKA speaking clarity)
        $aggroup3 = [];
        $aggroup3[] =& $mform->createElement('static', 'stext2', '', ' x &nbsp;');
        $aggroup3[] =& $mform->createElement('select', 'graderatioitem', '', $ratiogradeoptions);
        $mform->setDefault('graderatioitem', '--');
        $aggroup3[] =& $mform->createElement('static', 'stext11', '', '% )');
        $aggroup3[] =& $mform->createElement('static', 'stext12', '', ' + ' . get_string("bonusgrade", constants::M_COMPONENT));
        $mform->addGroup($aggroup3, 'aggroup3', '', '', false);

        // relevance
        /*
        $relevanceoptions = utils::get_relevancegrade_options();
        $mform->addElement('select', 'relevancegrade',get_string('relevancegrade', constants::M_COMPONENT), $relevanceoptions);
        $mform->addHelpButton('relevancegrade', 'relevancegrade', constants::M_MODNAME);
        $mform->addElement('static', 'stext32','', get_string('relevancegrade_details', constants::M_COMPONENT));
        */

        // suggestions
        /*
        $suggestionsoptions = utils::get_suggestionsgrade_options();
        $mform->addElement('select', 'suggestionsgrade',get_string('suggestionsgrade', constants::M_COMPONENT), $suggestionsoptions);
        $mform->addHelpButton('suggestionsgrade', 'suggestionsgrade', constants::M_MODNAME);
        $mform->addElement('static', 'stext42','', get_string('suggestionsgrade_details', constants::M_COMPONENT));
        */

        // AI grading options
        // A preset menu loads ready-made grade instructions into the box below it (amd/src/aiprompt.js).
        self::add_aiprompt_preset_select($mform, 'grading', 'markscheme');

        // How to give marks to the student.
        $mform->addElement(
            'textarea',
            'markscheme',
            get_string('markscheme', constants::M_COMPONENT),
            ['maxlen' => 50, 'rows' => 6, 'size' => 30]
        );
        $mform->setType('markscheme', PARAM_RAW);
        $mform->setDefault('markscheme', get_config(constants::M_COMPONENT, 'markscheme'));
        $mform->addHelpButton('markscheme', 'markscheme', constants::M_COMPONENT);

        // How to give feedback to the student, with its preset menu.
        self::add_aiprompt_preset_select($mform, 'feedback', 'feedbackscheme');
        $mform->addElement(
            'textarea',
            'feedbackscheme',
            get_string('feedbackscheme', constants::M_COMPONENT),
            ['maxlen' => 50, 'rows' => 5, 'size' => 30]
        );
        $mform->setType('feedbackscheme', PARAM_RAW);
        $mform->setDefault('feedbackscheme', get_config(constants::M_COMPONENT, 'feedbackscheme'));
        $mform->addHelpButton('feedbackscheme', 'feedbackscheme', constants::M_COMPONENT);

        // feedback options
        $langoptions = self::get_aifeedback_lang_options();
        $mform->addElement('select', 'feedbacklanguage', get_string('feedbacklanguage', constants::M_COMPONENT), $langoptions);
        $mform->setDefault('feedbacklanguage', $config->feedbacklanguage);

        // Settings the AI instructions can use as placeholders: {level}, {ai data1} and {ai data2}.
        $mform->addElement(
            'select',
            'targetlevel',
            get_string('targetlevel', constants::M_COMPONENT),
            self::get_targetlevel_options()
        );
        $mform->setType('targetlevel', PARAM_ALPHANUM);
        $mform->setDefault('targetlevel', '');
        $mform->addHelpButton('targetlevel', 'targetlevel', constants::M_COMPONENT);
        foreach (['aidata1', 'aidata2'] as $aidatafield) {
            $mform->addElement(
                'textarea',
                $aidatafield,
                get_string($aidatafield, constants::M_COMPONENT),
                ['rows' => 3, 'cols' => 60]
            );
            $mform->setType($aidatafield, PARAM_TEXT);
            $mform->addHelpButton($aidatafield, $aidatafield, constants::M_COMPONENT);
        }

        // bonus points
        for ($bonusno = 1; $bonusno <= 4; $bonusno++) {
            $bg = [];
            $bg[] =& $mform->createElement('static', 'stext2' . $bonusno, '', ' ');
            $bg[] =& $mform->createElement('select', 'bonuspoints' . $bonusno, '', $startgradeoptions);
            $mform->setDefault('bonuspoints' . $bonusno, 3);
            $bg[] =& $mform->createElement('static', 'stext22' . $bonusno, '', $pointsper);
            $bg[] =& $mform->createElement('select', 'bonus' . $bonusno, '', $bonusgradeoptions);
            if ($bonusno == 1) {
                $mform->setDefault('bonus' . $bonusno, 'targetwordspoken');
            } else {
                $mform->setDefault('bonus' . $bonusno, '--');
            }
            $grouptitle = $bonusno == 1 ? get_string('bonusgrade', constants::M_COMPONENT) : "";
            $mform->addGroup($bg, 'bonusgroup' . $bonusno, $grouptitle, '', false);
        }

        // grade options
        // for now we hard code this to latest attempt
        $mform->addElement('hidden', 'gradeoptions', constants::M_GRADELATEST);
        $mform->setType('gradeoptions', PARAM_INT);

        // preview AI grade options
        $mform->addElement('header', 'prompttester', get_string('prompttester', constants::M_COMPONENT));
        $mform->addElement('static', 'prompttesterinstructions', '', "<div>" . get_string('sampleanswerinstructions', constants::M_COMPONENT) . "</div>");
        $mform->addElement(
            'textarea',
            'sampleanswer',
            get_string('sampleanswer', constants::M_COMPONENT),
            ['maxlen' => 50, 'rows' => 6, 'size' => 30]
        );
        $mform->setType('sampleanswer', PARAM_RAW);
        $mform->setDefault('sampleanswer', '');
        $mform->addHelpButton('sampleanswer', 'sampleanswer', constants::M_COMPONENT);
        $mform->addElement('static', 'sampleanswereval', '', '<a class="' . constants::M_COMPONENT . '_sampleanswerbtn btn btn-secondary"
                id="id_sampleanswerbtn">'
            . get_string('sampleanswerevaluate', constants::M_COMPONENT) . '</a>' .
            '<div class="' . constants::M_COMPONENT . '_sampleanswereval" id="id_sampleanswereval"></div>');

        // Load any JS for the prompt tester.
        $props = [];
        $props['questiontextid'] = '#id_speakingtopic';
        $props['previewbtnid'] = '#id_sampleanswerbtn';
        $props['sampleanswerid'] = '#id_sampleanswer';
        $props['sampleanswerevalid'] = '#id_sampleanswereval';
        $props['maxmarksid'] = '';
        $props['markschemeid'] = '#id_markscheme';
        $props['feedbackschemeid'] = '#id_feedbackscheme';
        $props['regionid'] = '#id_region';
        $props['targetlanguageid'] = '#id_ttslanguage';
        $props['feedbacklanguageid'] = '#id_feedbacklanguage';
        $props['contextid'] = $context->id;
        $PAGE->requires->js_call_amd(constants::M_COMPONENT . '/aigradepreview', 'init', [$props]);
        $PAGE->requires->js_call_amd(constants::M_COMPONENT . '/aiprompt', 'init', [['contextid' => $context->id]]);
    } //end of add_mform_elements

    /**
     * Add a menu of AI instruction presets, which loads the chosen preset into an instructions box.
     *
     * The menu is not an activity setting: it is not saved, and it starts at "--" each time the form opens. The
     * site default instructions for a new activity go in data-default, so that replacing them does not need a
     * confirmation. Anything else in the box does.
     *
     * @param \MoodleQuickForm $mform
     * @param string $prompttype grading or feedback, one of constants::AIPROMPT_TYPES
     * @param string $target the name of the instructions box the preset is loaded into
     */
    protected static function add_aiprompt_preset_select($mform, string $prompttype, string $target) {
        $name = $prompttype . 'preset';
        $mform->addElement(
            'select',
            $name,
            get_string($name, constants::M_COMPONENT),
            self::get_aiprompt_options($prompttype),
            [
                'data-solo-aiprompt' => $prompttype,
                'data-target' => 'id_' . $target,
                'data-default' => (string) get_config(constants::M_COMPONENT, $target),
            ]
        );
        $mform->setType($name, PARAM_INT);
        $mform->setDefault($name, 0);
        $mform->addHelpButton($name, 'aipromptpreset', constants::M_COMPONENT);
    }



    public static function prepare_content_toggle($contentprefix, $mform, $context)
    {
        global $CFG;

        // display media options for speaking prompt
        $cp = $contentprefix;
        $m35 = $CFG->version >= 2018051700;

        $togglearray = [];
        $togglearray[] =& $mform->createElement('advcheckbox', $cp . 'addmedia', get_string('addmedia', constants::M_COMPONENT), '');
        $togglearray[] =& $mform->createElement('advcheckbox', $cp . 'addtext', get_string('addtext', constants::M_COMPONENT), '');
        $togglearray[] =& $mform->createElement('advcheckbox', $cp . 'addiframe', get_string('addiframe', constants::M_COMPONENT), '');
        $togglearray[] =& $mform->createElement('advcheckbox', $cp . 'addttsaudio', get_string('addttsaudio', constants::M_COMPONENT), '');
        $togglearray[] =& $mform->createElement('advcheckbox', $cp . 'addytclip', get_string('addytclip', constants::M_COMPONENT), '');
        $mform->addGroup($togglearray, $cp . 'togglearray', get_string('mediaoptions', constants::M_COMPONENT), [' '], false);

        // We assume they want to use some media
        $mform->setDefault($cp . 'addmedia', 1);

        //text area for a text block (really for model answer)
        $someid = \html_writer::random_id();
        $edoptions = solo_editor_no_files_options($context);
        //a bug prevents hideif working, but putting it in a group works dandy
        $groupelements = [];
        $groupelements[] = &$mform->createElement(
            'editor',
            $cp . 'text_editor',
            get_string('content_text', constants::M_COMPONENT),
            array('id' => $someid, 'wrap' => 'virtual', 'style' => 'width: 100%;', 'rows' => '5'),
            $edoptions
        );
        $mform->setDefault($cp . 'text_editor', ['text' => '', 'format' => FORMAT_HTML]);
        $mform->setType($cp . 'text_editor', PARAM_RAW);
        $mform->addGroup($groupelements, $cp . 'text', get_string('content_text', constants::M_COMPONENT), array(' '), false);
        if ($m35) {
            $mform->hideIf($cp . 'text', $cp . 'addtext', 'neq', 1);
        } else {
            $mform->disabledIf($cp . 'text', $cp . 'addtext', 'neq', 1);
        }


        // Speaking topic upload
        $filemanageroptions = solo_filemanager_options($context);
        $mform->addElement(
            'filemanager',
            $cp . 'media', // topicmedia , modelmedia
            get_string('content_media', constants::M_COMPONENT),
            null,
            $filemanageroptions
        );
        $mform->addHelpButton($cp . 'media', 'content_media', constants::M_MODNAME);
        if ($m35) {
            $mform->hideIf($cp . 'media', $cp . 'addmedia', 'neq', 1);
        } else {
            $mform->disabledIf($cp . 'media', $cp . 'addmedia', 'neq', 1);
        }

        // Speaking topic iframe
        $mform->addElement('text', $cp . 'iframe', get_string('content_iframe', constants::M_COMPONENT), ['size' => 100]);
        $mform->setType($cp . 'iframe', PARAM_RAW);
        $mform->addHelpButton($cp . 'iframe', 'content_iframe', constants::M_MODNAME);
        if ($m35) {
            $mform->hideIf($cp . 'iframe', $cp . 'addiframe', 'neq', 1);
        } else {
            $mform->disabledIf($cp . 'iframe', $cp . 'addiframe', 'neq', 1);
        }

        // Speaking topic TTS
        switch ($cp) {
            case 'topic':
            case 'model':
                $mform->addElement('textarea', $cp . 'tts', get_string('content_tts', constants::M_COMPONENT), ['wrap' => 'virtual', 'style' => 'width: 100%;']);
                $mform->setType($cp . 'tts', PARAM_RAW);
                $mform->addHelpButton($cp . 'tts', 'content_tts', constants::M_MODNAME);
                if ($m35) {
                    $mform->hideIf($cp . 'tts', $cp . 'addttsaudio', 'neq', 1);
                } else {
                    $mform->disabledIf($cp . 'tts', $cp . 'addttsaudio', 'neq', 1);
                }
                break;
        }

        $voiceoptions = self::get_tts_voices();
        $mform->addElement('select', $cp . 'ttsvoice', get_string('content_ttsvoice', constants::M_COMPONENT), $voiceoptions);
        $mform->setDefault($cp . 'ttsvoice', 'Amy');
        if ($m35) {
            $mform->hideIf($cp . 'ttsvoice', $cp . 'addttsaudio', 'neq', 1);
        } else {
            $mform->disabledIf($cp . 'ttsvoice', $cp . 'addttsaudio', 'neq', 1);
        }

        $speedoptions = self::get_ttsspeed_options();
        $mform->addElement('select', $cp . 'ttsspeed', get_string('content_ttsspeed', constants::M_COMPONENT), $speedoptions);
        $mform->setDefault($cp . 'ttsspeed', constants::TTSSPEED_SLOW);
        // $mform->addHelpButton($cp . 'ttsspeed', $cp . 'ttsspeed', constants::M_COMPONENT);
        if ($m35) {
            $mform->hideIf($cp . 'ttsspeed', $cp . 'addttsaudio', 'neq', 1);
        } else {
            $mform->disabledIf($cp . 'ttsspeed', $cp . 'addttsaudio', 'neq', 1);
        }

        // Question YouTube Clip
        $ytarray = [];
        $ytarray[] =& $mform->createElement('text', $cp . 'ytid', get_string('content_ytid', constants::M_COMPONENT), ['size' => 15, 'placeholder' => "Video ID/URL"]);
        $ytarray[] =& $mform->createElement('text', $cp . 'ytstart', get_string('content_ytstart', constants::M_COMPONENT), ['size' => 3, 'placeholder' => "Start"]);
        $ytarray[] =& $mform->createElement('html', 's - ');
        $ytarray[] =& $mform->createElement('text', $cp . 'ytend', get_string('content_ytend', constants::M_COMPONENT), ['size' => 3, 'placeholder' => "End"]);
        $ytarray[] =& $mform->createElement('html', 's');

        $mform->addGroup($ytarray, $cp . 'ytarray', get_string('ytclipdetails', constants::M_COMPONENT), [' '], false);
        $mform->setType($cp . 'ytid', PARAM_RAW);
        $mform->setType($cp . 'ytstart', PARAM_INT);
        $mform->setType($cp . 'ytend', PARAM_INT);

        if ($m35) {
            $mform->hideIf($cp . 'ytarray', $cp . 'addytclip', 'neq', 1);
        } else {
            $mform->disabledIf($cp . 'ytarray', $cp . 'addytclip', 'neq', 1);
        }
    }

    public static function prepare_file_and_json_stuff($moduleinstance, $modulecontext)
    {
        $filemanageroptions = solo_filemanager_options($modulecontext);
        $ednofileoptions = solo_editor_no_files_options($modulecontext);
        $editors = solo_get_editornames();
        $filemanagers = solo_get_filemanagernames();

        $itemid = 0;
        foreach ($editors as $editor) {
            $formdata = file_prepare_standard_editor((object) $moduleinstance, $editor, $ednofileoptions, $modulecontext, constants::M_COMPONENT, $editor, $itemid);
        }
        foreach ($filemanagers as $fm) {
            $draftitemid = file_get_submitted_draft_itemid($fm);
            file_prepare_draft_area(
                $draftitemid,
                $modulecontext->id,
                constants::M_COMPONENT,
                $fm,
                $itemid,
                $filemanageroptions
            );
            $moduleinstance->{$fm} = $draftitemid;
        }

        // autograde options
        if (isset($moduleinstance->autogradeoptions)) {
            $agoptions = json_decode($moduleinstance->autogradeoptions);
            $moduleinstance->graderatioitem = $agoptions->graderatioitem;
            $moduleinstance->gradewordcount = $agoptions->gradewordcount;
            $moduleinstance->gradebasescore = $agoptions->gradebasescore;
            if (isset($agoptions->relevancegrade)) {
                $moduleinstance->relevancegrade = $agoptions->relevancegrade;
            } else {
                $moduleinstance->relevancegrade = constants::RELEVANCE_NONE;
            }
            if (isset($agoptions->aigradeitem)) {
                $moduleinstance->aigradeitem = $agoptions->aigradeitem;
            } else {
                $moduleinstance->aigradeitem = constants::AIGRADE_NONE;
            }

            for ($bonusno = 1; $bonusno <= 4; $bonusno++) {
                $moduleinstance->{'bonuspoints' . $bonusno} = $agoptions->{'bonuspoints' . $bonusno};
                $moduleinstance->{'bonus' . $bonusno} = $agoptions->{'bonus' . $bonusno};
            }
        }

        // make sure the media upload fields are in the correct state

        $fs = get_file_storage();
        $itemid = 0;
        $mediasets = ['topic', 'model'];
        foreach ($mediasets as $prefix) {

            $files = $fs->get_area_files(
                $modulecontext->id,
                constants::M_COMPONENT,
                $prefix . 'media',
                $itemid
            );
            if ($files) {
                $moduleinstance->{$prefix . 'addmedia'} = 1;
            } else {
                $moduleinstance->{$prefix . 'addmedia'} = 0;
            }
            if (!empty($moduleinstance->{$prefix . 'text'})) {
                $moduleinstance->{$prefix . 'addtext'} = 1;
            } else {
                $moduleinstance->{$prefix . 'addtext'} = 0;
            }
            if (!empty($moduleinstance->{$prefix . 'tts'})) {
                $moduleinstance->{$prefix . 'addttsaudio'} = 1;
            } else {
                $moduleinstance->{$prefix . 'addttsaudio'} = 0;
            }
            if (!empty($moduleinstance->{$prefix . 'iframe'})) {
                $moduleinstance->{$prefix . 'addiframe'} = 1;
            } else {
                $moduleinstance->{$prefix . 'addiframe'} = 0;
            }
            if (!empty($moduleinstance->{$prefix . 'ytid'})) {
                $moduleinstance->{$prefix . 'addytclip'} = 1;
            } else {
                $moduleinstance->{$prefix . 'addytclip'} = 0;
            }
        }

        return $moduleinstance;

    }//end of prepare_file_and_json_stuff

    public static function super_trim($str)
    {
        if ($str == null) {
            return '';
        } else {
            $str = trim($str);
            return $str;
        }
    }


    /**
     * Fetch the AI grade and feedback for a student's response.
     *
     * Goes to Cloud Poodll, or to the Moodle AI provider chosen in the plugin settings.
     *
     * @param string $token The Cloud Poodll token.
     * @param string $region
     * @param string $ttslanguage The activity language, eg en-US.
     * @param bool $isspeech The response is a speech transcript.
     * @param string $studentresponse
     * @param \stdClass $instructions feedbackscheme, feedbacklanguage, markscheme, maxmarks, questiontext, modeltext
     * @param int|null $contextid The activity's context, for the Moodle AI action register.
     * @return \stdClass|false correctedtext, and marks and feedback where given, or false on failure.
     */
    public static function fetch_ai_grade(
        $token,
        $region,
        $ttslanguage,
        $isspeech,
        $studentresponse,
        $instructions,
        $contextid = null
    ) {
        global $USER;

        if (aimanager::uses_moodle_ai()) {
            return (new aimanager($contextid, $ttslanguage))->autograde($studentresponse, $instructions, $isspeech);
        }
        $instructionsjson = json_encode($instructions);
        // The REST API we are calling
        $functionname = 'local_cpapi_call_ai';

        // The processing is slightly different for speech and text.
        $action = $isspeech ? 'autograde_speech' : 'autograde_text';

        $params = [];
        $params['wstoken'] = $token;
        $params['wsfunction'] = $functionname;
        $params['moodlewsrestformat'] = 'json';
        $params['action'] = $action;
        $params['appid'] = 'mod_solo';
        $params['prompt'] = $instructionsjson;
        $params['language'] = $ttslanguage;
        $params['subject'] = $studentresponse;
        $params['region'] = $region;
        $params['owner'] = hash('md5', $USER->username);

        // log.debug(params);

        $serverurl = self::get_cloud_poodll_server() . '/webservice/rest/server.php';
        $response = self::curl_fetch($serverurl, $params);
        if (!self::is_json($response)) {
            return false;
        }
        $payloadobject = json_decode($response);

        // returnCode > 0  indicates an error
        if (!isset($payloadobject->returnCode) || $payloadobject->returnCode > 0) {
            return false;
            // if all good, then lets return
        } else if ($payloadobject->returnCode === 0) {
            return self::decode_ai_grade($payloadobject->returnMessage);
        } else {
            return false;
        }
    }

    /**
     * Turn the AI grade Cloud Poodll sent back into an object.
     *
     * A mark of 0 is kept: it is a real grade. Callers treat a missing or null mark as "no AI grade".
     *
     * @param string $autograderesponse The JSON the AI returned.
     * @return \stdClass|false correctedtext, marks and feedback, or false if it is not JSON.
     */
    public static function decode_ai_grade($autograderesponse) {
        if (\core_text::strlen((string) $autograderesponse) === 0 || !self::is_json($autograderesponse)) {
            return false;
        }
        $autogradeobj = json_decode($autograderesponse);
        if (isset($autogradeobj->feedback) && $autogradeobj->feedback == null) {
            unset($autogradeobj->feedback);
        }
        return $autogradeobj;
    }

    public static function is_complete($rule, $moduleinstance, $cm, $userid)
    {
        $attempthelper = new \mod_solo\attempthelper($cm);
        switch ($rule) {
            case constants::COMPLETION_ALLSTEPS:
                $latestcompleteattempt = $attempthelper->fetch_latest_complete_attempt($userid);
                if ($latestcompleteattempt) {
                    return true;
                } else {
                    return false;
                }
            default:
                return false;
        }
    }

    /**
     * Creates an array that represents all the current grades that
     * can be chosen using the given grading type.
     *  COPY of same function in moodlelib .. modified to handle decimal numbers
     *
     * Negative numbers
     * are scales, zero is no grade, and positive numbers are maximum
     * grades.
     *
     * @param int $gradingtype
     * @return array
     */
    public static function make_grades_menu($gradingtype)
    {
        global $DB;

        $grades = array();
        if ($gradingtype < 0) {
            if ($scale = $DB->get_record('scale', array('id' => (-$gradingtype)))) {
                return make_menu_from_list($scale->scale);
            }
        } else if ($gradingtype > 0) {
            for ($i = $gradingtype; $i >= 0; $i = $i - .5) {
                $grades[$i . ''] = $i . ' / ' . $gradingtype;
            }
            return $grades;
        }
        return $grades;
    }



    /**
     *
     * Convert string json returned from LLM call to an object,
     * if it is not valid json apend as string to new object
     *
     * @param string $feedback
     * @return \stdClass
     */
    public static function process_aigrade_feedback(string $feedback)
    {
        if (preg_match('/\{[^{}]*\}/', $feedback, $matches)) {
            // Array $matches[1] contains the captured text inside the braces.
            $feedback = $matches[0];
        }
        $contentobject = json_decode($feedback);
        if (json_last_error() === JSON_ERROR_NONE) {
            $contentobject->feedback = trim($contentobject->feedback);
            $contentobject->feedback = preg_replace(['/\[\[/', '/\]\]/'], '"', $contentobject->feedback);
            // $disclaimer = get_config('qtype_aitext', 'disclaimer');
            // $disclaimer = str_replace("[[model]]", $this->model, $disclaimer);
            // $contentobject->feedback .= ' '.$this->llm_translate($disclaimer);
        } else {
            $contentobject = (object) [
                "feedback" => $feedback,
                "marks" => null,
            ];
        }
        return $contentobject;
    }

    //This function takes the 2-character language code ($lang) as input and returns the corresponding locale code.
    public static function lang_to_locale($lang)
    {
        switch ($lang) {
            case 'ar':
                return 'ar-AE'; // Assuming Arabic (Modern Standard) is the default
            case 'en':
                return 'en-US'; // Assuming US English is the default
            case 'es':
                return 'es-ES'; // Assuming Spanish (Spain) is the default
            case 'fr':
                return 'fr-FR'; // Assuming French (France) is the default
            case 'id':
                return 'id-ID'; // Assuming Indonesian (Indonesia) is the default
            case 'ja':
                return 'ja-JP'; // Assuming Japanese (Japan) is the default
            case 'ko':
                return 'ko-KR'; // Assuming Korean (South Korea) is the default
            case 'pt':
                return 'pt-BR'; // Assuming Brazilian Portuguese is the default
            case 'ru':
            case 'rus':
                return 'ru-RU'; // Assuming Russian (Russia) is the default
            case 'zh':
                return 'zh-CN'; // Assuming Chinese (Simplified, China) is the default
            case 'zh_tw':
                return 'zh-TW'; // Assuming Chinese (Traditional, Taiwan) is the default
            case 'af':
                return 'af-ZA'; // Assuming Afrikaans (South Africa) is the default
            case 'bn':
                return 'bn-BD'; // Assuming Bengali (Bangladesh) is the default
            case 'bs':
                return 'bs-Latn-BA'; // Assuming Bosnian (Latin, Bosnia and Herzegovina) is the default
            case 'bg':
                return 'bg-BG'; // Assuming Bulgarian (Bulgaria) is the default
            case 'ca':
                return 'ca-ES'; // Assuming Catalan (Spain) is the default
            case 'hr':
                return 'hr-HR'; // Assuming Croatian (Croatia) is the default
            case 'cs':
                return 'cs-CZ'; // Assuming Czech (Czech Republic) is the default
            case 'da':
                return 'da-DK'; // Assuming Danish (Denmark) is the default
            case 'nl':
                return 'nl-NL'; // Assuming Dutch (Netherlands) is the default
            case 'fi':
                return 'fi-FI'; // Assuming Finnish (Finland) is the default
            case 'de':
                return 'de-DE'; // Assuming German (Germany) is the default
            case 'el':
                return 'el-GR'; // Assuming Greek (Greece) is the default
            case 'ht':
                return 'ht-HT'; // Assuming Haitian Creole (Haiti) is the default
            case 'he':
                return 'he-IL'; // Assuming Hebrew (Israel) is the default
            case 'hi':
                return 'hi-IN'; // Assuming Hindi (India) is the default
            case 'hu':
                return 'hu-HU'; // Assuming Hungarian (Hungary) is the default
            case 'is':
                return 'is-IS'; // Assuming Icelandic (Iceland) is the default
            case 'it':
                return 'it-IT'; // Assuming Italian (Italy) is the default
            case 'lv':
                return 'lv-LV'; // Assuming Latvian (Latvia) is the default
            case 'lt':
                return 'lt-LT'; // Assuming Lithuanian (Lithuania) is the default
            case 'ms':
                return 'ms-MY'; // Assuming Malay (Malaysia) is the default
            case 'mt':
                return 'mt-MT'; // Assuming Maltese (Malta) is the default
            case 'nb':
                return 'nb-NO'; // Assuming Norwegian Bokmål (Norway) is the default
            case 'fa':
                return 'fa-IR'; // Assuming Persian (Iran) is the default
            case 'pl':
                return 'pl-PL'; // Assuming Polish (Poland) is the default
            case 'ro':
                return 'ro-RO'; // Assuming Romanian (Romania) is the default
            case 'sr':
                return 'sr-Latn-RS'; // Assuming Serbian (Latin, Serbia) is the default
            case 'sk':
                return 'sk-SK'; // Assuming Slovak (Slovakia) is the default
            case 'sl':
                return 'sl-SI'; // Assuming Slovenian (Slovenia) is the default
            case 'sw':
                return 'sw-KE'; // Assuming Swahili (Kenya) is the default
            case 'sv':
                return 'sv-SE'; // Assuming Swedish (Sweden) is the default
            case 'ta':
                return 'ta-IN'; // Assuming Tamil (India) is the default
            case 'tr':
                return 'tr-TR'; // Assuming Turkish (Turkey) is the default
            case 'uk':
                return 'uk-UA'; // Assuming Ukrainian (Ukraine) is the default
            case 'ur':
                return 'ur-PK'; // Assuming Urdu (Pakistan) is the default
            case 'cy':
                return 'cy-GB'; // Assuming Welsh (United Kingdom) is the default
            case 'vi':
                return 'vi-VN'; // Assuming Vietnamese (Vietnam) is the default
            default:
                return $lang; // If no match, return the original lang code
        }
    }


}
