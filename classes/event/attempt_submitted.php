<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Submission event.
 *
 * @package mod_writingfeedback
 * @copyright 2026
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace mod_writingfeedback\event;
defined('MOODLE_INTERNAL') || die();

/** Accepted essay; contains no personal content or secrets. */
class attempt_submitted extends \core\event\base {
    /** Metadata. */
    protected function init() {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
        $this->data['objecttable'] = 'writingfeedback_attempts';
    }
    /** Event label. */
    public static function get_name() {
        return get_string('saved', 'writingfeedback');
    }
    /** Safe description. */
    public function get_description() {
        return "The user with id '$this->userid' submitted writing attempt '$this->objectid'.";
    }
    /** Activity URL. */
    public function get_url() {
        return new \moodle_url('/mod/writingfeedback/view.php', ['id' => $this->contextinstanceid]);
    }
    /** Restore mapping. */
    public static function get_objectid_mapping() {
        return ['db' => 'writingfeedback_attempts', 'restore' => 'writingfeedback_attempt'];
    }
}
