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
 * @package    enrol_attributes
 * @author     Nicolas Dunand <Nicolas.Dunand@unil.ch>
 * @copyright  2012-2018 Université de Lausanne {@link http://www.unil.ch}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();
require_once $CFG->dirroot . '/enrol/attributes/locallib.php';
require_once $CFG->dirroot.'/group/lib.php';

/**
 * Database enrolment plugin implementation.
 *
 * @author  Petr Skoda - based on code by Martin Dougiamas, Martin Langhoff and others
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class enrol_attributes_plugin extends enrol_plugin {

    protected $name;

    /**
     * Handle profile field updates
     * @param \core\event\base $event
     * @return void
     */
    public static function handle_profile_update(\core\event\base $event) {
        global $DB;
        
        // Get the affected user's ID
        $userid = $event->relateduserid ?? $event->userid;
        if (!$userid) {
            return; // No user to process
        }

        // Invalidate cache to ensure fresh data
        $cache = cache::make('enrol_attributes', 'dbquerycache');
        $cache->purge();
        
        // Get all active attribute enrolment instances
        $enrol_instances = $DB->get_records('enrol', array(
            'enrol' => 'attributes',
            'status' => 0
        ));
        
        foreach ($enrol_instances as $instance) {
            // Check if the user is enrolled in this course
            // CORRECCIÓN: Eliminar filtro de status para revisar todas las inscripciones, no solo las activas
            $user_enrolment = $DB->get_record('user_enrolments', array(
                'enrolid' => $instance->id,
                'userid' => $userid
            ));
            
            if (!$user_enrolment) {
                continue; // User not enrolled
            }
            
            // Check if the user still meets the conditions
            try {
                $arraysql = self::arraysyntax_tosql(self::attrsyntax_toarray($instance->customtext1));
            } catch (moodle_exception $e) {
                // Never unenrol anybody on the basis of an invalid rule: skip the instance.
                self::log_invalid_rule($instance->id, $e);
                continue;
            }
            
            $select = 'SELECT DISTINCT u.id FROM {user} u';
            $where = ' WHERE u.id = ? AND u.deleted = 0 AND ';
            
            $sql = $select . $arraysql['select'] . $where . $arraysql['where'];
            $params = array_merge(array($userid), $arraysql['params']);
            
            $still_valid = $DB->record_exists_sql($sql, $params);
            
            if (!$still_valid) {
                // The user no longer meets the conditions
                $enrol_plugin = new self();

                switch ($instance->customint1) {
                    case ENROL_ATTRIBUTES_WHENEXPIREDREMOVE:
                        // Unenrol the user and log the event
                        $enrol_plugin->unenrol_user($instance, $userid);

                        // B2: remove the user only from the groups configured on THIS
                        // enrol instance (customtext1.groups), never from all course
                        // groups. Other enrol instances may still legitimately want to
                        // keep the user in their groups.
                        $enrol_plugin->remove_user_from_instance_groups($instance, $userid);
                        break;

                    case ENROL_ATTRIBUTES_WHENEXPIREDSUSPEND:
                        // Suspend the user
                        $enrol_plugin->update_user_enrol($instance, $userid, ENROL_USER_SUSPENDED);

                        // No need to remove from groups when only suspended
                        break;
                }
            }
            else if ($user_enrolment->status != ENROL_USER_ACTIVE) {
                // B3: the user's enrolment is suspended (or expired) while the rule
                // is still valid. Reactivate like the scheduled-task path does, so
                // the event path and the cron path behave identically.
                // (WHENEXPIREDDONOTHING instances never suspend, so there is nothing
                // to reactivate for them.)
                $enrol_plugin = new self();
                $enrol_plugin->update_user_enrol($instance, $userid, ENROL_USER_ACTIVE);
            }
        }
    }

    /**
     * Process login event
     * @param \core\event\user_loggedin $event
     * @return true|void
     */
    public static function process_login(\core\event\user_loggedin $event) {
        global $CFG, $DB;
        // we just received the event from the authentication system; check if well-formed:
        if (!$event->userid) {
            // didn't get an user ID, return as there is nothing we can do
            return true;
        }
        if (in_array('shibboleth', get_enabled_auth_plugins())
            && $_SERVER['SCRIPT_FILENAME'] == $CFG->dirroot . '/auth/shibboleth/index.php') {
            // we did get this event from the Shibboleth authentication plugin,
            // so let's try to make the relevant mappings, ensuring that necessary profile fields exist and Shibboleth attributes are provided:
            $customfieldrecords = $DB->get_records('user_info_field');
            $customfields = array();
            foreach ($customfieldrecords as $customfieldrecord) {
                $customfields[] = $customfieldrecord->shortname;
            }
            $mapping = array();
            $mappings_str = explode("\n", str_replace("\r", '', get_config('enrol_attributes', 'mappings')));
            foreach ($mappings_str as $mapping_str) {
                if (preg_match('/^\s*([^: ]+)\s*:\s*([^: ]+)\s*$/', $mapping_str, $matches)
                    && array_key_exists($matches[1], $_SERVER)
                    && in_array($matches[2], $customfields)) {
                    $mapping[$matches[1]] = $matches[2];
                }
            }
            if (count($mapping)) {
                // now update user profile data from Shibboleth params received as part of the event:
                $user = $DB->get_record('user', ['id' => $event->userid], '*', MUST_EXIST);
                foreach ($mapping as $shibattr => $fieldname) {
                    if (isset($_SERVER[$shibattr])) {
                        $propertyname = 'profile_field_' . $fieldname;
                        $user->$propertyname = $_SERVER[$shibattr];
                    }
                }
                require_once($CFG->dirroot . '/user/profile/lib.php');
                profile_save_data($user);
            }
        }
        // last, process the actual enrolments, whether we're using Shibboleth authentication or not:
        self::process_enrolments($event);
    }

    /**
     * @param \core\event\user_loggedin|null $event
     * @param int|null $instanceid
     * @return int|void
     */
    public static function process_enrolments($event = null, $instanceid = null) {
        global $DB;
        $nbenrolled = 0;
        $nbdbqueries = 0;
        $nbcachequeries = 0;
        $nbpossunenrol = 0;
        $nbpossenrol = 0;
        $nbunenrolled = 0;
        $possible_unenrolments = array();

        $cache = cache::make('enrol_attributes', 'dbquerycache');

        if ($instanceid) {
            // We're processing one particular instance, making sure it's active
            $enrol_attributes_records = $DB->get_records('enrol', array(
                    'enrol'  => 'attributes',
                    'status' => 0,
                    'id'     => $instanceid
            ));
        }
        else {
            // We're processing all active instances,
            // because a user just logged in
            // OR we're running the scheduled task
            $enrol_attributes_records = $DB->get_records('enrol', array(
                    'enrol'  => 'attributes',
                    'status' => 0
            ));
            if (!is_null($event)) {
                // This is a login triggering
                if (!get_config('enrol_attributes', 'observelogins')) {
                    // Admin has decided not to process logins to save performance.
                    return;
                }
                // Let's check if there are any potential unenroling instances
                $userid = (int)$event->userid;
                $possible_unenrolments =
                        $DB->get_records_sql("SELECT id, enrolid, userid FROM {user_enrolments} WHERE userid = ? AND enrolid IN ( SELECT id FROM {enrol} WHERE enrol = 'attributes' AND customint1 > 0 ) ",
                                array($userid));
            } else {
                $possible_unenrolments =
                        $DB->get_records_sql("SELECT id, enrolid, userid FROM {user_enrolments} WHERE enrolid IN ( SELECT id FROM {enrol} WHERE enrol = 'attributes' AND customint1 > 0 ) ",
                                array());
            }
        }

        // are we to unenrol/suspend from anywhere?
        foreach ($possible_unenrolments as $id => $user_enrolment) {
            $nbpossunenrol++;
            // we only want output if runnning within the scheduled task
            if (!$event && !$instanceid && $nbpossunenrol % 1000 === 0 && isset($_SERVER['argv'][0]) && is_string($_SERVER['argv'][0]) && strpos($_SERVER['argv'][0], 'phpunit') === FALSE) {
                mtrace('-', '');
            }

            $unenrol_attributes_record = $DB->get_record('enrol', array(
                    'enrol'  => 'attributes',
                    'status' => 0,
                    'id'     => $user_enrolment->enrolid
            ));

            if (!$unenrol_attributes_record) {
                continue;
            }

            if ($unenrol_attributes_record->customint1 == ENROL_ATTRIBUTES_WHENEXPIREDDONOTHING) {
                continue;
            }

            $select = 'SELECT DISTINCT u.id FROM {user} u';
            $where = ' WHERE u.deleted=0 AND ';
            try {
                $arraysql = self::arraysyntax_tosql(self::attrsyntax_toarray($unenrol_attributes_record->customtext1));
            } catch (moodle_exception $e) {
                // Never unenrol anybody on the basis of an invalid rule: skip the instance.
                self::log_invalid_rule($unenrol_attributes_record->id, $e);
                continue;
            }
            // B1: cache key must depend on the rule SQL only, never on the user id.
            // A user-scoped key would cache per-user result sets which go stale
            // once the profile data changes, leaving users unenrolled/enrolled wrongly.
            $dbquerycachekey = md5($select . serialize($arraysql) . $where);
            $users_cache = $cache->get($dbquerycachekey);
            if ($users_cache) {
                // json_decode(..., true) preserves the id keys of the encoded array.
                $users = json_decode($users_cache, true) ?? [];
                $nbcachequeries++;
            }
            else {
                $users = $DB->get_records_sql($select . $arraysql['select'] . $where . $arraysql['where'],
                        $arraysql['params']);
                $nbdbqueries++;
                $cache->set($dbquerycachekey, json_encode($users));
            }

            if (!array_key_exists($user_enrolment->userid, $users)) {
                // User is to be either unenrolled or suspended
                $enrol_attributes_instance = new enrol_attributes_plugin();
                if ($unenrol_attributes_record->customint1 == ENROL_ATTRIBUTES_WHENEXPIREDREMOVE) {
                    $enrol_attributes_instance->unenrol_user($unenrol_attributes_record, (int)$user_enrolment->userid);

                    // B2: remove the user only from the groups configured on THIS
                    // enrol instance (customtext1.groups), never from all course
                    // groups. Other enrol instances may still legitimately want to
                    // keep the user in their groups.
                    // (Core unenrol_user() already purges all course groups on the
                    // user's last enrolment; this call is the safe no-op there.)
                    $enrol_attributes_instance->remove_user_from_instance_groups($unenrol_attributes_record, $user_enrolment->userid);
                } elseif ($unenrol_attributes_record->customint1 == ENROL_ATTRIBUTES_WHENEXPIREDSUSPEND) {
                    $enrol_attributes_instance->update_user_enrol($unenrol_attributes_record, (int)$user_enrolment->userid,
                            ENROL_USER_SUSPENDED);
                    // No need to remove from groups when only suspended
                }
                $nbunenrolled++;
            }
        }

        // are we to enrol anywhere?
        foreach ($enrol_attributes_records as $enrol_attributes_record) {
            $nbpossenrol++;
            if (!$event && !$instanceid && isset($_SERVER['argv'][0]) && is_string($_SERVER['argv'][0]) && strpos($_SERVER['argv'][0], 'phpunit') === FALSE) {
                // we only want output if runnning within the scheduled task
                mtrace('+', '');
            }

            $enroldetails = json_decode($enrol_attributes_record->customtext1 ?? '');
            if (isset($enroldetails->rules)) {
                $rules = $enroldetails->rules;
            } else {
                // skip this record, as it is malformed
                continue;
            }
            $configured_profilefields = explode(',', get_config('enrol_attributes', 'profilefields'));
            foreach ($rules as $rule) {
                if (!isset($rule->param) && !isset($rule->rules)) {
                    continue 2; // Rule malformed.
                }
                if (isset($rule->param) && !in_array($rule->param, $configured_profilefields)) {
                    continue 2; // Rule uses a param that's not allowed in the plugin settings.
                }
            }
            $enrol_attributes_instance = new enrol_attributes_plugin();
            $enrol_attributes_instance->name = $enrol_attributes_record->name;

            $select = 'SELECT DISTINCT u.id FROM {user} u';
            if ($event) { // called by an event, i.e. user login
                $userid = (int)$event->userid;
            }
            try {
                $arraysql = self::arraysyntax_tosql(self::attrsyntax_toarray($enrol_attributes_record->customtext1));
            } catch (moodle_exception $e) {
                self::log_invalid_rule($enrol_attributes_record->id, $e);
                continue;
            }

            // B1: the cache key must be derived from the rule SQL only, without the
            // per-login user filter. The user-scoped variant cached one user's result
            // set under a user-specific key, so stale cached sets could keep
            // unenrolments from ever happening (the 'users are not unenrolled' bug).
            // We therefore cache the full rule result set and intersect it with the
            // single user afterwards.
            $dbquerycachekey = md5($select . serialize($arraysql));
            $users_cache = $cache->get($dbquerycachekey);
            if ($users_cache) {
                // json_decode(..., true) preserves the id keys of the encoded array.
                $users = json_decode($users_cache, true) ?? [];
                $nbcachequeries++;
            } else {
                $users = $DB->get_records_sql($select . $arraysql['select'] . ' WHERE u.deleted=0 AND ' . $arraysql['where'],
                        $arraysql['params']);
                $nbdbqueries++;
                $cache->set($dbquerycachekey, json_encode($users));
            }
            if ($event) {
                // Only the logging-in user is relevant when triggered by a login event.
                $users = array_intersect_key($users, array($userid => true));
            }
            foreach ($users ?? [] as $user) {
                // json_decode(..., true) returned plain arrays, enrol_user() expects objects.
                if (!is_object($user)) {
                    $user = (object)$user;
                }
                $recovergrades = null;
                $ue = $DB->get_record('user_enrolments', array('enrolid' => $enrol_attributes_record->id, 'userid' => $user->id));
                if ($ue && $ue->status != ENROL_USER_ACTIVE) {
                    // B4: a suspended user must only be reactivated when the rule is
                    // still valid. $users is the rule result set, so the user is
                    // matched here; but WHENEXPIREDDONOTHING instances (customint1 == 0)
                    // never unenrol/suspend anyone, so a suspension on those must have
                    // a different cause (e.g. manual suspension) and must NOT be
                    // silently undone by a rule sync.
                    if ($enrol_attributes_record->customint1 == ENROL_ATTRIBUTES_WHENEXPIREDDONOTHING) {
                        continue;
                    }
                }
                if (is_enrolled(context_course::instance($enrol_attributes_record->courseid), $user)) {
                    $recovergrades = false; // do not try to recover grades if user is already enrolled
                }
                // Specify ENROL_USER_ACTIVE to ensure suspended users are reactivated
                $enrol_attributes_instance->enrol_user($enrol_attributes_record, $user->id,
                        $enrol_attributes_record->roleid, 0, 0, ENROL_USER_ACTIVE, $recovergrades);
                $nbenrolled++;
                
                // Start modification
                $groups = json_decode($enrol_attributes_record->customtext1, true)['groups'] ?? [];
                foreach ($groups as $groupid) {
                    groups_add_member($groupid, $user->id);
                }
                // End modification
            }
        }

        if (!$event && !$instanceid && isset($_SERVER['argv'][0]) && is_string($_SERVER['argv'][0]) && strpos($_SERVER['argv'][0], 'phpunit') === FALSE) {
            // we only want output if runnning within the scheduled task
            mtrace("\n" . 'enrol_attributes : ' . $nbdbqueries . ' DB queries.');
            mtrace('enrol_attributes : ' . $nbcachequeries . ' cache queries.');
            mtrace('enrol_attributes : ' . $nbpossenrol . ' enrolment instances.');
            mtrace('enrol_attributes : ' . $nbpossunenrol . ' possible unenrolments.');
            mtrace('enrol_attributes : ' . $nbunenrolled . ' unenrolments.');
            mtrace('enrol_attributes : enrolled ' . $nbenrolled . ' users.');
        }

        return $nbenrolled;
    }

    /**
     * @param stdClass $instance
     * @param int      $groupid
     * @param int      $userid
     *
     * @throws coding_exception
     */
    public function restore_group_member($instance, $groupid, $userid) {
        global $CFG;
        require_once("$CFG->dirroot/group/lib.php");
        groups_add_member($groupid, $userid);
    }

    /**
     * Removes the user from the groups configured on the given enrol instance
     * (customtext1.groups). This is instance-scoped by design: other enrol
     * instances of the same course may legitimately want to keep the user in
     * their groups (B2). Core unenrol_user() already purges all course groups
     * when the user's last enrolment in the course goes away.
     *
     * @param stdClass $instance enrol instance record ({enrol} row)
     * @param int      $userid
     */
    public function remove_user_from_instance_groups($instance, $userid) {
        $groups = json_decode($instance->customtext1 ?? '', true)['groups'] ?? [];
        if (!is_array($groups)) {
            return;
        }
        foreach ($groups as $groupid) {
            if (groups_is_member($groupid, $userid)) {
                groups_remove_member($groupid, $userid);
            }
        }
    }

    /**
     * Reports an enrol instance skipped because its stored rule is invalid.
     *
     * From the command line (cron, scheduled and ad hoc tasks such as "Force") the message goes through
     * mtrace(), so it is kept in the task logs (Site administration > Server > Tasks > Task logs).
     * Elsewhere (web requests such as a login, unit tests) error_log() is used: mtrace() would echo into
     * the page, and debugging() would stop the page on sites using a pretty exception handler (Whoops).
     *
     * @param int $instanceid
     * @param moodle_exception $e
     */
    protected static function log_invalid_rule($instanceid, moodle_exception $e): void {
        $message = 'enrol_attributes: instance ' . (int)$instanceid . ' skipped, invalid rule: ' . $e->getMessage();
        if (CLI_SCRIPT && !PHPUNIT_TEST) {
            mtrace($message);
        } else {
            error_log($message);
        }
    }

    public static function attrsyntax_toarray($attrsyntax) { // TODO : protected
        global $DB;

        $attrsyntax_object = json_decode($attrsyntax ?? '');
        $rules = $attrsyntax_object->rules ?? null;

        $customuserfields = array();
        foreach ($DB->get_records('user_info_field') as $customfieldrecord) {
            $customuserfields[$customfieldrecord->id] = $customfieldrecord->shortname;
        }

        return array(
                'customuserfields' => $customuserfields,
                'rules'            => $rules
        );
    }

    /**
     * Rule-joining operators accepted in a rule tree (case-insensitive).
     */
    public const ALLOWED_COND_OPS = ['and', 'or'];

    /**
     * Comparison operators accepted in a rule tree (the ones the rule editor offers).
     */
    public const ALLOWED_COMP_OPS = ['=', '!=', '<', '>', '<=', '>=', 'contains', 'notcontains', 'listitem'];

    /**
     * Maximum nesting depth of rule groups.
     */
    public const MAX_RULE_DEPTH = 20;

    /**
     * Validates a rule tree decoded from customtext1.
     *
     * The rule JSON comes from a client-editable textarea (or from a course backup), so it must never be
     * trusted: operators are checked against a fixed allowlist and the structure is checked before any
     * SQL is built from it.
     *
     * @param mixed $rules the 'rules' array of the decoded customtext1
     * @param array|null $allowedparams if given, the profile field shortnames a rule may use
     * @param int $depth current nesting depth (internal)
     * @throws moodle_exception 'invalidrule' when the tree is not valid
     */
    public static function validate_rules($rules, ?array $allowedparams = null, int $depth = 0): void {
        if ($depth > self::MAX_RULE_DEPTH) {
            throw new moodle_exception('invalidrule', 'enrol_attributes', '', 'too many nested groups');
        }
        if (!is_array($rules)) {
            throw new moodle_exception('invalidrule', 'enrol_attributes', '', 'rules must be a list');
        }
        foreach ($rules as $rule) {
            if (!is_object($rule)) {
                throw new moodle_exception('invalidrule', 'enrol_attributes', '', 'each rule must be an object');
            }
            if (isset($rule->cond_op) && (!is_string($rule->cond_op)
                    || !in_array(strtolower($rule->cond_op), self::ALLOWED_COND_OPS, true))) {
                throw new moodle_exception('invalidrule', 'enrol_attributes', '', 'unsupported cond_op');
            }
            if (isset($rule->value) && !is_scalar($rule->value)) {
                throw new moodle_exception('invalidrule', 'enrol_attributes', '', 'value must be a string');
            }
            if (isset($rule->value) && $rule->value === 'ANY') {
                continue;
            }
            if (isset($rule->rules)) {
                self::validate_rules($rule->rules, $allowedparams, $depth + 1);
                continue;
            }
            if (!isset($rule->param) || !is_string($rule->param)) {
                throw new moodle_exception('invalidrule', 'enrol_attributes', '', 'missing profile field');
            }
            if ($allowedparams !== null && !in_array($rule->param, $allowedparams, true)) {
                throw new moodle_exception('invalidrule', 'enrol_attributes', '', 'profile field not allowed');
            }
            if (isset($rule->comp_op) && (!is_string($rule->comp_op)
                    || !in_array($rule->comp_op, self::ALLOWED_COMP_OPS, true))) {
                throw new moodle_exception('invalidrule', 'enrol_attributes', '', 'unsupported comp_op');
            }
        }
    }

    /**
     * Builds the SQL fragments matching a rule tree.
     *
     * The tree is validated first; operators are then mapped to fixed SQL fragments, so no string coming
     * from the rule JSON is ever concatenated into the query. Values are always bound as parameters.
     *
     * @param array $arraysyntax as returned by attrsyntax_toarray()
     * @param int $join_id join counter (internal, used for recursion)
     * @return array ['select' => string, 'where' => string, 'params' => array]
     * @throws moodle_exception 'invalidrule' when the rule tree is not valid
     */
    public static function arraysyntax_tosql($arraysyntax, &$join_id = 0) {
        self::validate_rules($arraysyntax['rules'] ?? null);
        return self::build_rules_sql($arraysyntax, $join_id);
    }

    /**
     * Recursive part of arraysyntax_tosql(); expects an already validated rule tree.
     *
     * @param array $arraysyntax
     * @param int $join_id
     * @return array
     */
    protected static function build_rules_sql($arraysyntax, &$join_id) {
        global $DB;
        $comparisonsql = ['=' => '=', '!=' => '<>', '<' => '<', '>' => '>', '<=' => '<=', '>=' => '>='];
        $select = '';
        $where = '1=1';
        $params = array();
        $customuserfields = $arraysyntax['customuserfields'];
        foreach ($arraysyntax['rules'] as $rule) {
            $where .= (isset($rule->cond_op) && strtolower($rule->cond_op) === 'or') ? ' OR ' : ' AND ';
            // first just check if we have a value 'ANY' to enroll all people :
            if (isset($rule->value) && $rule->value === 'ANY') {
                $where .= '1=1';
                continue;
            }
            if (isset($rule->rules)) {
                $sub_arraysyntax = array(
                        'customuserfields' => $customuserfields,
                        'rules'            => $rule->rules
                );
                $sub_sql = self::build_rules_sql($sub_arraysyntax, $join_id);
                $select .= ' ' . $sub_sql['select'] . ' ';
                $where .= ' ( ' . $sub_sql['where'] . ' ) ';
                $params = array_merge($params, $sub_sql['params']);
            } elseif ($customkey = array_search($rule->param, $customuserfields, true)) {
                // custom user field actually exists
                $join_id++;
                $data = 'd' . $join_id . '.data';
                $select .= ' INNER JOIN {user_info_data} d' . $join_id . ' ON d' . $join_id . '.userid = u.id AND d' .
                        $join_id . '.fieldid = ' . (int)$customkey;
                $value = (string)($rule->value ?? '');
                $comp_op = $rule->comp_op ?? 'listitem';

                if ($comp_op === 'contains') {
                    $where .= ' (' . $DB->sql_like($DB->sql_compare_text($data), '?') . ')';
                    $params[] = '%' . $value . '%';
                } else if ($comp_op === 'notcontains') {
                    $where .= ' (' . $DB->sql_compare_text($data) . ' NOT LIKE ' . $DB->sql_compare_text('?') . ')';
                    $params[] = '%' . $value . '%';
                } else if (isset($comparisonsql[$comp_op])) {
                    $where .= ' (' . $DB->sql_compare_text($data) . ' ' . $comparisonsql[$comp_op] . ' ' .
                            $DB->sql_compare_text('?') . ')';
                    $params[] = $value;
                } else {
                    // listitem.
                    $where .= ' (' . $DB->sql_compare_text($data) . ' = ' . $DB->sql_compare_text('?') .
                            ' OR ' . $DB->sql_like($DB->sql_compare_text($data), '?') .
                            ' OR ' . $DB->sql_like($DB->sql_compare_text($data), '?') .
                            ' OR ' . $DB->sql_like($DB->sql_compare_text($data), '?') . ')';
                    array_push(
                        $params,
                        $value,
                        '%;' . $value,
                        $value . ';%',
                        '%;' . $value . ';%'
                    );
                }
            } else {
                // The profile field does not exist (any more): the condition can never be met.
                // Appending nothing here used to produce invalid SQL ("... AND  AND ...").
                $where .= '1=0';
            }
        }
        $where = preg_replace('/^1=1 AND ?/', '', $where);
        $where = preg_replace('/^1=1 OR/', '', $where);
        $where = preg_replace('/^1=1/', '', $where);

        if($where === '') {
            // Must be FALSE in any database without causing syntax error
            $where = '1=0';
        } else {
            $where = " ( $where ) ";
        }

        return array(
                'select' => $select,
                'where'  => $where,
                'params' => $params
        );
    }

    /**
     * Validates that an enrolment instance belongs to the given course.
     * Throws a moodle_exception if the instance does not belong to the course.
     *
     * @param stdClass $enrolrecord the enrol record (from the {enrol} table)
     * @param int $courseid the course id the action was requested for
     * @throws moodle_exception when the instance does not belong to the course
     */
    public static function validate_instance_course($enrolrecord, int $courseid): void {
        if (!$enrolrecord || (int)$enrolrecord->courseid !== $courseid) {
            throw new moodle_exception('invalidcourseid', 'error');
        }
    }

    public static function purge_instance($instanceid) {
        global $DB;
        $enrolplugininstance = new self();

        if($instanceid) {
            $enrol_attributes_record = $DB->get_record('enrol', ['id' => $instanceid]);
            $enrolment_records = $DB->get_recordset('user_enrolments', ['enrolid'  => $enrol_attributes_record->id]);
            foreach ($enrolment_records as $record) {
                $enrolplugininstance->unenrol_user($enrol_attributes_record, $record->userid);
            }
            $enrolment_records->close();

            return true;
        }

        return false;
    }

    /**
     * Returns link to page which may be used to add new instance of enrolment plugin in course.
     *
     * @param int $courseid
     *
     * @return moodle_url page url
     */
    public function get_newinstance_link($courseid) {
        $context = context_course::instance($courseid);

        if (!has_capability('moodle/course:enrolconfig', $context) or !has_capability('enrol/attributes:config',
                        $context)) {
            return null;
        }
        $configured_profilefields = explode(',', get_config('enrol_attributes', 'profilefields'));
        if (!strlen(array_shift($configured_profilefields))) {
            // no profile fields are configured for this plugin
            return null;
        }

        // multiple instances supported - different roles with different password
        return new moodle_url('/enrol/attributes/edit.php', array('courseid' => $courseid));
    }

    /**
     * Restore instance and map settings.
     *
     * Group ids stored in customtext1 are mapped to their newly restored
     * counterparts via the restore 'group' mapping (populated by
     * restore_groups_structure_step, which runs before the enrolments step).
     * Groups that could not be mapped (e.g. groups were not included in the
     * backup) are dropped and a debugging notice is emitted.
     *
     * @param restore_enrolments_structure_step $step
     * @param stdClass                          $data
     * @param stdClass                          $course
     * @param int                               $oldid
     */
    public function restore_instance(restore_enrolments_structure_step $step, stdClass $data, $course, $oldid) {
        if ($step->get_task()->get_target() !== backup::TARGET_NEW_COURSE) {
            return false;
        }

        if (!empty($data->customtext1)) {
            $details = json_decode($data->customtext1);
            // The backup file may have been crafted: refuse rules the editor could not have produced.
            try {
                self::validate_rules($details->rules ?? null);
            } catch (moodle_exception $e) {
                $step->log('enrol_attributes: instance ' . $oldid . ' not restored, invalid rule: ' . $e->getMessage(),
                        backup::LOG_WARNING);
                return false;
            }
            if (isset($details->rules)) {
                // Map the configured group ids to their restored equivalents.
                $groupids = [];
                foreach ($details->groups ?? [] as $oldgroupid) {
                    if ($newgroupid = $step->get_mappingid('group', $oldgroupid)) {
                        $groupids[] = $newgroupid;
                    } else {
                        debugging('enrol_attributes: group id ' . $oldgroupid .
                                ' for instance ' . $oldid . ' could not be mapped during course restore, dropping group assignment.',
                                DEBUG_DEVELOPER);
                    }
                }
                $details->groups = $groupids;
                $data->customtext1 = json_encode($details);
            }
        }

        $instanceid = $this->add_instance($course, (array)$data);
        $step->set_mapping('enrol', $oldid, $instanceid);
    }

    /**
     * Is it possible to delete enrol instance via standard UI?
     *
     * @param object $instance
     *
     * @return bool
     */
    public function can_delete_instance($instance) {
        $context = context_course::instance($instance->courseid);

        return has_capability('enrol/attributes:config', $context);
    }

    /**
     * Is it possible to hide/show enrol instance via standard UI?
     *
     * @param stdClass $instance
     *
     * @return bool
     */
    public function can_hide_show_instance($instance) {
        $context = context_course::instance($instance->courseid);

        return has_capability('enrol/attributes:config', $context);
    }

    /**
     * Returns edit icons for the page with list of instances
     *
     * @param stdClass $instance
     *
     * @return array
     */
    public function get_action_icons(stdClass $instance) {
        global $OUTPUT;

        if ($instance->enrol !== 'attributes') {
            throw new coding_exception('invalid enrol instance!');
        }
        $context = context_course::instance($instance->courseid);

        $icons = array();

        if (has_capability('enrol/attributes:config', $context)) {
            $editlink = new moodle_url("/enrol/attributes/edit.php", array(
                    'courseid' => $instance->courseid,
                    'id'       => $instance->id
            ));
            $icons[] = $OUTPUT->action_icon($editlink,
                    new pix_icon('i/edit', get_string('edit'), 'core', array('class' => 'icon')));
        }

        return $icons;
    }

   /**
    * Does this plugin allow manual changes in user_enrolments table?
    *
    * All plugins allowing this must implement 'enrol/xxx:manage' capability
    *
    * @param stdClass $instance course enrol instance
    * @return bool - true means it is possible to change enrol period and status in user_enrolments table
    */
    public function allow_manage(stdClass $instance) {
        return true;
    }

    /**
     * Returns enrolment instance manage link.
     *
     * By defaults looks for manage.php file and tests for manage capability.
     *
     * @param navigation_node $instancesnode
     * @param stdClass $instance
     *
     * @return moodle_url;
     * @throws \coding_exception|\moodle_exception
     */
    public function add_course_navigation($instancesnode, stdClass $instance) {
        if ($instance->enrol !== 'attributes') {
            throw new coding_exception('Invalid enrol instance type!');
        }

        $context = context_course::instance($instance->courseid);
        if (has_capability('enrol/attributes:config', $context)) {
            $managelink = new moodle_url('/enrol/attributes/edit.php', array(
                    'courseid' => $instance->courseid,
                    'id'       => $instance->id
            ));
            $instancesnode->add($this->get_instance_name($instance), $managelink, navigation_node::TYPE_SETTING);
        }
    }
}