<?php
/**
 * EGroupware - SmallParT - business logic
 *
 * @link https://www.egroupware.org
 * @package smallpart
 * @subpackage setup
 * @license https://spdx.org/licenses/AGPL-3.0-or-later.html GNU Affero General Public License v3.0 or later
 */

namespace EGroupware\SmallParT;

use EGroupware\Api;
use EGroupware\Api\Etemplate;
use EGroupware\Api\Acl;
use EGroupware\Api\Exception\WrongParameter;
use EGroupware\Api\Link;
use EGroupware\Api\Vfs;
use EGroupware\Stylite\SmallPart\VideoS3;
use notifications;
use Symfony\Component\Console\Question\Question;

/**
 * smallPART - business logic
 *
 * ACL in smallPART:
 *
 * - to create a new course a user needs an explicit course-admin right (ACL app/location smallpart/admin)
 *
 * - courses are subscribable by
 *   + implicit all members of the organisation (group) set in the course
 *   + members of other groups with a read grant from either the course-owner or the organisation of the course
 *   + individual users with read grant from the course-owner or -organisation
 *
 * - only subscribed users can "watch" / participate in a course
 *
 * - courses can be edited / administrated by:
 *   + EGroupware administrators
 *   + course-owner/-admin
 *   + users with explicit edit grant of the course-owner (proxy rights)
 *
 * - videos have following published states
 *   + Draft (not listed or accessible for students)
 *   + Published with optional begin and/or end (always listed, but only accessible inside timeframe to students)
 *   + Published, but depending on other test-video finished
 *   + Unavailable (listed, but not accessible for students, eg. while scoring tests)
 *   + Readonly (listed, accessible, but no longer modifiable)
 *
 * --> implicit rights match old smallPART app with an organisation field migrated to primary group of the users
 * --> explicit rights allow to make courses available outside the organisation or delegate admin rights to a proxy
 */
class Bo
{
	const APPNAME = 'smallpart';
	const ACL_ADMIN_LOCATION = 'admin';

	/**
	 * Set to false to suppress all push messages, eg. while importing a whole course
	 */
	public bool $push_enabled = true;

	/**
	 * Allow r/o teacher interface
	 */
	const ACL_READ = 1;
	/**
	 * Allow all modification in teacher interface, but administrative stuff like locking a course
	 */
	const ACL_MODIFY = 2;
	/**
	 * Allow administrative stuff like locking a course
	 */
	const ACL_ADMIN = 4;
	/**
	 * Roles are combinations of ACL_* bits
	 */
	const ROLE_STUDENT = 0;
	const ROLE_TUTOR = self::ACL_READ;
	const ROLE_TEACHER = self::ACL_READ | self::ACL_MODIFY;
	const ROLE_ADMIN = self::ACL_READ | self::ACL_MODIFY | self::ACL_ADMIN;

	/**
	 * Current user
	 *
	 * @var int
	 */
	protected $user;

	/**
	 * Instance of storage object
	 *
	 * @var So
	 */
	protected $so;

	/**
	 * ACL grants from other users and organisations/groups
	 *
	 * @var array account_id => rights pairs
	 */
	protected $grants;

	/**
	 * Memberships of current user
	 *
	 * @var array of account_id
	 */
	protected $memberships;

	/**
	 * Current use is a course-admin aka can create courses
	 *
	 * A super-admin (EGroupware Admins) or users with explicit smallpart self::ACL_ADMIN_LOCATION ("admin") rights.
	 *
	 * @var boolean
	 */
	protected $is_admin;

	/**
	 * Site configuration
	 *
	 * @var array
	 */
	protected $config;
	/**
	 * Course configuration settings
	 */
	protected const COURSE_CONFIG_SETTINGS = [
		'no_free_comment',
		'lf_cats_for_everyone'
	];

	/**
	 * @var self
	 */
	private static $instance;
	/**
	 * @var array[course_id]=>user_role Some ACL caching
	 */
	private array $course_acl;

	/**
	 * Constructor
	 *
	 * @param int $account_id =null default current user
	 */
	public function __construct(int $_account_id = null)
	{
		$this->user = $_account_id ?: (int)$GLOBALS['egw_info']['user']['account_id'];
		$this->so = new So($this->user);

		$this->config = Api\Config::read(self::APPNAME);

		$this->grants = $GLOBALS['egw']->acl->get_grants(Bo::APPNAME, false, $this->user) ?: [];

		// give implicit read/subscribe grants for all memberships
		$this->memberships = $GLOBALS['egw']->accounts->memberships($this->user, true) ?: [];
		foreach ($this->memberships as $account_id)
		{
			$this->grants[$account_id] |= ACL::READ;
		}

		// if now course-admin, remove standard EGroupware grant for own entries
		if (!($this->is_admin = self::isSuperAdmin() || $GLOBALS['egw']->acl->get_rights(self::ACL_ADMIN_LOCATION, self::APPNAME)))
		{
			unset($this->grants[$this->user]);
		}

		if ($this->user == $GLOBALS['egw_info']['user']['account_id'])
		{
			self::$instance = $this;
		}
		// Some ACL caching
		$this->course_acl = [];
	}

	/**
	 * Singleton to get instance of Bo class (for current user)
	 *
	 * @return Bo
	 */
	public static function getInstance()
	{
		if (!isset(self::$instance))
		{
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Fetch rows to display
	 *
	 * @param array $query
	 * @param array& $rows =null
	 * @param array& $readonlys =null
	 * @return int total number of rows
	 */
	public function get_rows($query, array &$rows = null, array &$readonlys = null)
	{
		// never show closed courses, unless explicitly filtered by them
		$query['col_filter']['course_closed'] = '0';

		// translated our filter for the storage layer
		switch ($query['filter'])
		{
			case 'subscribed':
				$query['col_filter'][] = Api\Db\SqlFragment::raw('subscribed.account_id IS NOT NULL');
				break;
			case 'available':
				$query['col_filter'][] = Api\Db\SqlFragment::raw('subscribed.account_id IS NULL');
				break;
			case 'closed':
				if (self::checkTeacher())
				{
					$query['col_filter']['course_closed'] = 1;    // only closed
				}
				break;
		}
		// ACL filter (expanded by so->search to (course_owner OR course_org)
		// as Bo does NOT extend So, $this->so->get_rows() does NOT call Bo::search() and therefore we need the ACL filter here too
		$query['col_filter']['acl'] = array_keys($this->grants);

		return $this->so->get_rows($query, $rows, $readonlys);
	}

	/**
	 * Return criteria array for a given search pattern
	 *
	 * We handle quoted text, wildcards and boolean operators (+/-, AND/OR).  If
	 * the pattern is '#' followed by an integer, the search is limited to just
	 * the primary key.
	 *
	 * @param string $_pattern search pattern incl. * or ? as wildcard, if no wildcards used we append and prepend one!
	 * @param string &$wildcard ='' on return wildcard char to use, if pattern does not already contain wildcards!
	 * @param string &$op ='AND' on return boolean operation to use, if pattern does not start with ! we use OR else AND
	 * @param string $extra_col =null extra column to search
	 * @param array $search_cols =[] List of columns to search.  If not provided, all columns in $this->db_cols will be considered
	 *  allows to specify $search_cfs parameter with key 'search_cfs', which has precedence over $search_cfs parameter
	 * @param null|bool|string|string[] $search_cfs null: do it only for Api\Storage, false: never do it, or string type(s) of cfs to search, e.g. "url-email"
	 * @return array or column => value pairs
	 */
	public function search2criteria($_pattern,&$wildcard='',&$op='AND',$extra_col=null, $search_cols=[],$search_cfs=null)
	{
		return $this->so->search2criteria($_pattern, $wildcard, $op, $extra_col, $search_cols, $search_cfs);
	}

	/**
	 * Searches db for courses matching searchcriteria
	 *
	 * '*' and '?' are replaced with sql-wildcards '%' and '_'
	 *
	 * For a union-query you call search for each query with $start=='UNION' and one more with only $order_by and $start set to run the union-query.
	 *
	 * @param array|string $criteria array of key and data cols, OR string with search pattern (incl. * or ? as wildcards)
	 * @param boolean|string|array $only_keys =true True returns only keys, False returns all cols. or
	 *    comma seperated list or array of columns to return
	 * @param string $order_by ='' fieldnames + {ASC|DESC} separated by colons ',', can also contain a GROUP BY (if it contains ORDER BY)
	 * @param string|array $extra_cols ='' string or array of strings to be added to the SELECT, eg. "count(*) as num"
	 * @param string $wildcard ='' appended befor and after each criteria
	 * @param boolean $empty =false False=empty criteria are ignored in query, True=empty have to be empty in row
	 * @param string $op ='AND' defaults to 'AND', can be set to 'OR' too, then criteria's are OR'ed together
	 * @param mixed $start =false if != false, return only maxmatch rows begining with start, or array($start,$num), or 'UNION' for a part of a union query
	 * @param array $filter =null if set (!=null) col-data pairs, to be and-ed (!) into the query without wildcards
	 * @param string $join ='' sql to do a join, added as is after the table-name, eg. "JOIN table2 ON x=y" or
	 *    "LEFT JOIN table2 ON (x=y AND z=o)", Note: there's no quoting done on $join, you are responsible for it!!!
	 * @return array|NULL array of matching rows (the row is an array of the cols) or NULL
	 */
	function &search($criteria, $only_keys = True, $order_by = '', $extra_cols = '', $wildcard = '', $empty = False, $op = 'AND',
					 $start = false, $filter = null, $join = '', $need_full_no_count = false)
	{
		// ACL filter (expanded by so->search to (course_owner OR course_org)
		$filter['acl'] = array_keys($this->grants);

		return $this->so->search($criteria, $only_keys, $order_by, $extra_cols, $wildcard, $empty, $op, $start, $filter, $join, $need_full_no_count);
	}

	/**
	 * Get last course, video and other data of a user
	 *
	 * @param int $account_id =null default $this->user
	 * @return array|null array with values or null if nothing saved
	 */
	public function lastVideo($account_id = null)
	{
		return $this->so->lastVideo($account_id ?: $this->user);
	}

	/**
	 * Set last course, video and other data of a user
	 *
	 * @param array $data values for keys "course_id", "video_id", ...
	 * @param ?array $last if given, only write if $data contains a position for same video
	 * @param int $account_id =null default $this->user
	 * @return ?boolean
	 * @throws Api\Exception\WrongParameter
	 */
	public function setLastVideo(array $data, ?array $last=null, $account_id = null)
	{
		return $this->so->setLastVideo($data, $account_id ?: $this->user);
	}

	/**
	 * List (subscribed) courses of current user
	 *
	 * @param bool $subscribed=true true: show only subscribed course, show all courses user has rights to see
	 * @return array course_id => course_name pairs
	 */
	public function listCourses($subscribed=true)
	{
		return $this->so->query_list('course_name', So::COURSE_TABLE . '.course_id AS course_id',
			$subscribed ? ['account_id' => $this->user] : [], 'course_name ASC');
	}

	/**
	 * List videos
	 *
	 * Draft videos/tests are NOT listed for participants, every other state is!
	 *
	 * @param array $where video_id or query eg. ['video_id' => $ids]
	 * @param bool $name_only =false true: return name as value
	 * @param bool $no_drafts = null Exclude drafts, unless user is tutor (true = exclude anyway, false = include)
	 * @param bool $add_status =true
	 * @param ?bool $read_cfs true: read only video_specific cfs, false: read no cfs, null: read also course-specific cfs
	 * @return array video_id => array with data pairs or video_name, if $name_only
	 */
	public function listVideos(array $where, bool $name_only = false, ?bool $no_drafts = null, bool $add_status=true, ?bool $read_cfs=false)
	{
		// hide draft and target videos from non-staff, target only for listing not reading a single video
		if(!empty($where['course_id']) && ($no_drafts || $no_drafts === null && ($no_drafts = !$this->isTutor($where))))
		{
			if (!empty($where['video_id']))
			{
				$where[] = Api\Db\SqlFragment::raw('video_published != '.self::VIDEO_DRAFT);
			}
			else
			{
				$where[] = Api\Db\SqlFragment::raw('video_published NOT IN ('.self::VIDEO_DRAFT.','.self::VIDEO_TARGET.')');
			}
		}
		$videos = $this->so->listVideos($where, $read_cfs);
		foreach ($videos as $video_id => &$video)
		{
			// check target video has question answered for it
			if ($video['video_published'] == self::VIDEO_TARGET)
			{
				// ToDo
			}
			if (!isset($no_drafts) && $video['video_published'] == self::VIDEO_DRAFT && !$this->isTutor($video) ||
				// if access to material is limited (beyond course-participants), check current user has access (staff always has!)
				$video['video_limit_access'] && !$this->isTutor($video) && !in_array($this->user, $video['video_limit_access']))
			{
				unset($videos[$video_id]);
				continue;
			}
			if ($name_only)
			{
				$video = self::videoLabel($video, $add_status);
			}
			else
			{
				$video['status'] = self::videoStatus($video);
				switch($video['video_type'])
				{
					case 'pdf':
						$video['mime_type'] = 'application/pdf';
						break;
					case 'youtube':
						$video['mime_type'] = 'video/x-youtube';
						break;
					case 'mpeg':
						$video['mime_type'] = 'audio/mpeg';
						break;
					default:
						$video['mime_type'] = 'video/'.$video['video_type'];
						break;
				}
				// data predating the 26.1.002 migration, or imported from an older export, carries the
				// simulated flag as a comment-visibility option no other code understands any more
				if ((int)$video['video_options'] === self::COMMENTS_SIMULATED_LIVE_SESSION)
				{
					$video['video_options'] = self::COMMENTS_SHOW_ALL;
					$video['video_livefeedback_simulated'] = 1;
				}
				if (($lf = $this->so->readLivefeedback($video['course_id'], $video_id)))
				{
					$video['livefeedback'] = $lf;
					$video['livefeedback_session'] = !empty($lf['session_endtime']) ? 'ended' : (!empty($lf['session_starttime']) ? 'running' : 'not-started');
					if($video['livefeedback_session'] == 'running' && $lf['host'] == $GLOBALS['egw_info']['user']['account_id'])
					{
						$video['livefeedback_session'] = 'hosting';
					}
					$video['mime_type'] = 'video/x-livefeedback';
				}
				// do not make sensitive information (video, question) available to participants
				if (!($video['accessible'] = $this->videoAccessible($video, $video['is_admin'], true, $video['error_msg'])))
				{
					unset($video['video_src'], $video['video_url'], $video['video_question']);
				}
				else
				{
					if ($video['accessible'] === "readonly" && $video['video_published'] != self::VIDEO_READONLY &&
						$video['video_test_options'] & self::TEST_OPTION_VIDEO_READONLY_AFTER_TEST)
					{
						$video['video_published'] = self::VIDEO_READONLY;
						$video['video_options'] = self::COMMENTS_HIDE_OTHER_STUDENTS;
					}
					try {
						$video['video_src'] = $this->videoSrc($video);
					}
					catch (\Exception $e) {
						// ignore error to not stall whole UI or other videos
					}
				}

				if ($video['video_type'] == 'webm' && is_array($lf) && !empty($lf['session_endtime']) && !empty($lf['session_starttime']))
				{
					// webm video has issues with providing duration because browser needs to load the whole file before being able to
					// show its duration. In order to tackle this issue we just calculate the duration time base on session time and send it
					// via duration url param to be processed in client-side video widget
					$video['video_src'] = $video['video_src'].'?duration='. (Api\DateTime::to($lf['session_endtime'], 'ts') - Api\DateTime::to($lf['session_starttime'], 'ts'));
				}
			}
		}
		return $videos;
	}

	/**
	 * Create a video-label by appending the status in brackets after the name
	 *
	 * @param array $video
	 * @param bool $add_status =true
	 * @return mixed|string
	 */
	public static function videoLabel(array $video, bool $add_status=true)
	{
		$label = $video['video_name'];

		if ($add_status && ($status = self::videoStatus($video)) !== lang('Published'))
		{
			$label .= ' (' . $status . ')';
		}
		return $label;
	}

	/**
	 * Get all video-status (video_published) labels
	 *
	 * @param string $prefix to prefix all values with
	 * @return array[]
	 */
	public static function videoStatusLabels(string $prefix='')
	{
		return [
			[
				'value' => $prefix.Bo::VIDEO_DRAFT,
				'label' => lang('Draft'),
				'title' => lang('Only available to course admins'),
			],
			[
				'value' => $prefix.Bo::VIDEO_PUBLISHED,
				'label' => lang('Published'),
				'title' => lang('Available to participants during optional begin- and end-date and -time'),
			],
			[
				'value' => $prefix.Bo::VIDEO_PUBLISHED_PREREQUISITE,
				'label' => lang('Prerequisite'),
				'title' => lang('prerequisite completion of the video')
			],
			[
				'value' => $prefix.Bo::VIDEO_UNAVAILABLE,
				'label' => lang('Unavailable'),
				'title' => lang('Only available to course admins').' '.lang('eg. during scoring of tests'),
			],
			[
				'value' => $prefix.Bo::VIDEO_READONLY,
				'label' => lang('Readonly'),
				'title' => lang('Available, but no changes allowed eg. to let students view their test scores'),
			],
			[
				'value' => $prefix.Bo::VIDEO_TARGET,
				'label' => lang('Target'),
				'title' => lang('Available to students only after answering the video-question accordingly'),
			]
		];
	}

	/**
	 * Get the translated status of a material: draft, published, ...
	 *
	 * @param array $video
	 * @return string
	 */
	public static function videoStatus(array $video)
	{
		switch($video['video_published'])
		{
			case self::VIDEO_DRAFT:
				$status = lang('Draft');
				break;
			case self::VIDEO_PUBLISHED:
				if (isset($video['video_published_start'], $video['video_published_end']) &&
					Api\DateTime::to($video['video_published_start'], 'ts') > Api\DateTime::to('now', 'ts'))
				{
					$status = Api\DateTime::server2user($video['video_published_start'], '').' - '.
						Api\DateTime::server2user($video['video_published_end'], '');
				}
				elseif (isset($video['video_published_end']))
				{
					$status = '- '.Api\DateTime::server2user($video['video_published_end'], '');
				}
				elseif (isset($video['video_published_start']))
				{
					$status = Api\DateTime::server2user($video['video_published_start'], '').' -';
				}
				else
				{
					$status = lang('Published');
				}
				break;
			case self::VIDEO_PUBLISHED_PREREQUISITE:
				$status = lang("Prerequisite");
				break;
			case self::VIDEO_UNAVAILABLE:
				$status = lang('Unavailable');
				break;
			case self::VIDEO_READONLY:
				$status = lang('Readonly');
				break;
			case self::VIDEO_TARGET:
				$status = lang('Target');
				break;
		}
		if ($video['video_test_duration'] || $video['video_test_options'] || $video['video_test_display'])
		{
			$status = ($video['video_test_duration'] ? lang('Test %1min', $video['video_test_duration']) : lang('Test')).
				', '.$status;
		}
		return $status;
	}

	/**
	 * Check if video is accessible by current user
	 *
	 * @param int|array $video_id video_id or video-data
	 * @param ?boolean& $is_admin =null on return true: for course-admins, false: participants, null: neither
	 * @param bool $check_test_running
	 * @param ?string& $error_msg reason why returning false
	 * @param bool $check_as_student =false true: check for student/participant ignoring possible higher role of current user
	 * @param ?array &$video on return full video-data
	 * @return boolean|"readonly"|null true: accessible by students, false: not accessible, only "readonly" accessible
	 * 	null: test not yet running, but can be started by participant
	 * @throws Api\Exception\WrongParameter
	 */
	public function videoAccessible($video_id, &$is_admin=null, $check_test_running=true, &$error_msg=null, $check_as_student=false, array &$video=null)
	{
		if (is_scalar($video = $video_id) && !($video = $this->readVideo($video_id)))
		{
			$is_admin = null;
			$error_msg = lang('Entry not found!');
			return false;
		}
		$is_admin = !$check_as_student && $this->isTutor($video['course_id']) ?:
			($this->isParticipant($video['course_id']) ? false : null);

		// Owner or editor
		if($this->videoEditable($video))
		{
			return true;
		}

		// no admin or participant --> no access
		if(!isset($is_admin) && !$this->isParticipant($video['course_id']))
		{
			$error_msg = lang('Permission denied!');
			return false;
		}
		// apply readonly for course-admins too, thought they can change the status
		if ($video['video_published'] == self::VIDEO_READONLY)
		{
			return "readonly";
		}
		// course admins always have access to all videos
		if ($is_admin)
		{
			return true;
		}
		$now = new Api\DateTime('now');
		// participants only if video is published AND in (optional) time-frame OR readonly
		if ($video['video_published'] == self::VIDEO_PUBLISHED &&
			(isset($video['video_published_start']) && $video['video_published_start'] && $video['video_published_start'] > $now ||
				(isset($video['video_published_end']) && $video['video_published_end'] && $video['video_published_end'] <= $now)))
		{
			$error_msg = lang('Access outside publishing timeframe!');
			return false;
		}
		// participants only if video is published with prerequisites and prerequisites are met
		if($video['video_published'] == self::VIDEO_PUBLISHED_PREREQUISITE &&
			!$this->checkComplete($video['video_published_prerequisite'])
		)
		{
			$error_msg = lang('Prerequisites have not been met');
			return false;
		}

		// if we have a test-duration, check if test is started and still running
		if ($check_test_running && $video['video_test_duration'] > 0)
		{
			if (($ret = $this->testRunning($video, $time_left, $error_msg)) === false &&
				$video['video_test_options'] && self::TEST_OPTION_VIDEO_READONLY_AFTER_TEST)
			{
				$ret = "readonly";
			}
			return $ret;
		}
		if($video['video_published'] != self::VIDEO_PUBLISHED && $video['video_published'] != self::VIDEO_PUBLISHED_PREREQUISITE)
		{
			$error_msg = lang('This video is currently NOT accessible!');
		}
		return in_array($video['video_published'], [self::VIDEO_PUBLISHED, self::VIDEO_PUBLISHED_PREREQUISITE, self::VIDEO_TARGET]);
	}

	/**
	 * Check if video is published: state not draft or before publishing date
	 *
	 * @param int|array $video
	 */
	public function videoPublished($video)
	{
		if (is_scalar($video) && !($video = $this->readVideo($video)))
		{
			throw new Api\Exception\NotFound();
		}
		if($video['video_published'] == self::VIDEO_PUBLISHED_PREREQUISITE)
		{
			return $this->so->checkComplete($video['video_published_precondition']);
		}
		return $video['video_published'] && (!isset($video['video_published_start']) ||
			$video['video_published_start'] >= new Api\DateTime('now'));
	}

	public function videoEditable($video)
	{
		if(is_scalar($video) && !($video = $this->readVideo($video)))
		{
			$is_admin = null;
			return false;
		}
		// Owner has access
		if($video['owner'] == $GLOBALS['egw_info']['user']['account_id'])
		{
			return true;
		}

		// course staff
		if($this->isStaff($video['course_id']))
		{
			return true;
		}

		// Additional editors via ACL
		if($GLOBALS['egw']->acl->check('V' . $video['video_id'], Acl::EDIT, Bo::APPNAME))
		{
			return true;
		}

		// no admin or participant --> no access
		return false;
	}

	/**
	 * Check test currently running
	 *
	 * @param int|array $video video_id or full video array incl. course_id
	 * @param int& $time_left=null time left from test duration or overall test time-frame
	 * @param ?string& $error_msg reason why returning false
	 * @return ?bool true: running for $time_left more seconds, null: can be started, false otherwise
	 */
	public function testRunning($video, &$time_left=null, &$error_msg=null)
	{
		if (!is_array($video) && !($video = $this->readVideo($video)))
		{
			throw new Api\Exception\NotFound();
		}
		$now = new Api\DateTime('now');

		if(!in_array($video['video_published'], [self::VIDEO_PUBLISHED, self::VIDEO_PUBLISHED_PREREQUISITE]))
		{
			$error_msg = lang('Video is not currently published!');
			return false;
		}
		if($video['video_published'] == self::VIDEO_PUBLISHED &&
			(isset($video['video_published_start']) && $video['video_published_start'] > $now ||
				isset($video['video_published_end']) && $video['video_published_end'] <= $now))
		{
			$error_msg = lang('Access outside publishing timeframe!');
			return false;	// not ready to start
		}
		$start = Overlay::testStarted($video['video_id'], null, $time);
		$time_left = 60*$video['video_test_duration'] - $time;
		if ($start === false || $time_left < 0)
		{
			$error_msg = lang('You already completed this test!');
		}
		return !$start ? $start : $time_left > 0;
	}

	const OPTION_CL_MEASUREMENT = 5;

	/**
	 * Start test for current user
	 *
	 * @param int|array $video video_id or full video array incl. course_id
	 * @param ?int& $video_time on return time of video when test was paused/stopped
	 * @return int
	 * @throws Api\Exception\NoPermission not inside test timeframe or no participant
	 * @throws Api\Exception\NotFound wrong video(_id)
	 * @throws Api\Exception\WrongParameter test already started
	 */
	public function testStart($video, &$video_time)
	{
		if (!is_array($video) && !($video = $this->readVideo($video)))
		{
			throw new Api\Exception\NotFound();
		}
		// check ACL, do NOT allow to start test on "readonly" video
		if ($this->videoAccessible($video, $is_admin, false) !== true)
		{
			throw new Api\Exception\NoPermission();
		}
		$ret = Overlay::testStart($video['video_id'], $video['course_id'], null, $is_admin, $video_time);

		if (($course = $this->read($video['course_id'])) && ($course['course_options'] & self::OPTION_CL_MEASUREMENT) === self::OPTION_CL_MEASUREMENT)
		{
			$this->recordCLMeasurement($video['course_id'], $video['video_id'], 'start', []);
		}
		return $ret;
	}

	/**
	 * Stop (or pause) running test
	 *
	 * Only paused tests can be restarted once stopped.
	 * Pause must be explicitly allowed in video_test_options.
	 *
	 * @param int|array $video video_id or full video array incl. course_id
	 * @param bool $stop =true true: stop, false: pause
	 * @param ?int $video_time
	 * @throws Api\Exception\NotFound video_id not found
	 * @throws Api\Exception\NoPermission video no accessible or pause not allowed
	 * @throws Api\Exception\WrongParameter test not running
	 */
	public function testStop($video, $stop=true, $video_time=null)
	{
		if (!is_array($video) && !($video = $this->readVideo($video)))
		{
			throw new Api\Exception\NotFound();
		}
		if ($video['accessible'] !== true || !$stop && !($video['video_test_options'] & self::TEST_OPTION_ALLOW_PAUSE))
		{
			throw new Api\Exception\NoPermission();
		}
		Overlay::testStop($video['video_id'], $video['course_id'], $stop, $video_time);

		if (($course = $this->read($video['course_id'])) && ($course['course_options'] & self::OPTION_CL_MEASUREMENT) === self::OPTION_CL_MEASUREMENT)
		{
			$this->recordCLMeasurement($video['course_id'], $video['video_id'], $stop ? 'stop' : 'pause', []);
		}
	}

	/**
	 * Start a simulated live session for the current user
	 *
	 * Deliberately not Bo::testStart(): a simulated session is not a test and must not record a
	 * cognitive-load measurement. It does share the per-student row Overlay::test*() keeps, which is
	 * why Materials rejects a simulated session that also has a test-duration.
	 *
	 * @param int $course_id
	 * @param int $video_id
	 * @return bool false if the session was already watched through and can not be started again
	 * @throws Api\Exception\NotFound wrong video_id
	 * @throws Api\Exception\NoPermission no participant, video not accessible or not a simulated session
	 */
	public function simulatedStart(int $course_id, int $video_id)
	{
		$this->simulatedVideo($course_id, $video_id);

		// already watched through --> nothing to start, the analysis interface is shown instead
		if (Overlay::testStarted($video_id) === false)
		{
			return false;
		}
		// $ignore_started, so interrupting and resuming the session does not fail
		Overlay::testStart($video_id, $course_id, null, true);

		return true;
	}

	/**
	 * Record that the current user watched a simulated live session through
	 *
	 * Can not be undone, exactly like a real live session the student took part in.
	 *
	 * @param int $course_id
	 * @param int $video_id
	 * @param ?int $video_time position in the video, in seconds
	 * @throws Api\Exception\NotFound wrong video_id
	 * @throws Api\Exception\NoPermission no participant, video not accessible or not a simulated session
	 */
	public function simulatedFinish(int $course_id, int $video_id, ?int $video_time=null)
	{
		$this->simulatedVideo($course_id, $video_id);

		// already finished --> nothing to do, do not let Overlay::testStop() throw over it
		if (Overlay::testStarted($video_id) === false)
		{
			return;
		}
		Overlay::testStop($video_id, $course_id, true, $video_time);
	}

	/**
	 * Read a material the current user may run a simulated live session on
	 *
	 * @param int $course_id
	 * @param int $video_id
	 * @return array
	 * @throws Api\Exception\NotFound wrong video_id
	 * @throws Api\Exception\NoPermission no participant, video not accessible or not a simulated session
	 */
	protected function simulatedVideo(int $course_id, int $video_id)
	{
		if (!($video = $this->readVideo($video_id)) || $video['course_id'] != $course_id)
		{
			throw new Api\Exception\NotFound();
		}
		if (!$this->isParticipant($course_id) || !$this->videoAccessible($video, $is_admin, false) ||
			empty($video['video_livefeedback_simulated']))
		{
			throw new Api\Exception\NoPermission();
		}
		return $video;
	}

	/**
	 * Get src/url to play video
	 *
	 * @param array $video
	 * @return string
	 */
	protected function videoSrc(array $video)
	{
		if (!empty($video['video_hash']))
		{
			return Api\Egw::link('/smallpart/Resources/Videos/Video/' . $video['course_id'] . '/' .
				$video['video_hash'] . '.' . $video['video_type']);
		}
		return self::checkVideoURL($video['video_url']);
	}

	/**
	 * Read one video
	 *
	 * @param int $video_id
	 * @param ?bool $read_cfs true: read only video_specific cfs, false: read no cfs, null: read also course-specific cfs
	 * @return array|null with video data
	 */
	public function readVideo($video_id, ?bool $read_cfs=null)
	{
		$videos = $this->listVideos(['video_id' => $video_id], false, false, true, $read_cfs);

		return $videos ? $videos[$video_id] : null;

	}

	/**
	 * Vfs directory holding a course's default-task attachments
	 *
	 * Deliberately outside any material's own "<video_id>/all/task/" directory, as the files belong
	 * to the course and are only borrowed by materials without a task of their own.
	 *
	 * @param int $course_id
	 * @return string
	 */
	public static function defaultTaskPath(int $course_id) : string
	{
		return '/apps/smallpart/' . $course_id . '/all/task/';
	}

	/**
	 * Vfs directory holding images inserted into a course's information text
	 *
	 * Under the course-level "all/" directory, so every participant can read them through the
	 * smallpart file-access hook, while a user's home or a group directory usually requires filemanager rights.
	 *
	 * @param int $course_id
	 * @return string without trailing slash, as the htmlarea upload appends one
	 */
	public static function courseInfoPath(int $course_id) : string
	{
		return '/apps/smallpart/' . $course_id . '/all/info';
	}

	/**
	 * Copy images the course information links from outside the course into courseInfoPath()
	 *
	 * An image picked from eg. the teacher's home or a group directory is linked where it is, and reading it
	 * there needs filemanager rights most participants don't have. A symlink would not help, as the access
	 * check runs on the link's target. So copy the file and point the image at the copy.
	 * Files already in the course's shared "all/" directory are left alone. Re-linking a file that was copied
	 * before reuses that copy, if the content is unchanged.
	 *
	 * @param array $course with course_id and course_info
	 * @return bool true if course_info was changed and needs to be stored
	 */
	public function copyCourseInfoImages(array &$course) : bool
	{
		if (empty($course['course_id']) || empty($course['course_info']) ||
			!preg_match_all('#(<img\s[^>]*?src=)(["\'])([^"\']*?/webdav\.php(/[^"\'?]+))\2#i', $course['course_info'], $matches, PREG_SET_ORDER))
		{
			return false;
		}
		$shared = '/apps/smallpart/' . (int)$course['course_id'] . '/all/';
		$dir = self::courseInfoPath((int)$course['course_id']);
		$replace = [];
		foreach($matches as $match)
		{
			// reverse Vfs::download_url(), which only additionally encodes space, plus and double quote
			$path = strtr(html_entity_decode($match[4], ENT_QUOTES), ['%20' => ' ', '%2B' => '+', '%22' => '"']);
			if (isset($replace[$match[0]]) || str_starts_with($path, $shared) ||
				!Api\Vfs::is_readable($path) || Api\Vfs::is_dir($path))
			{
				continue;
			}
			if (!Api\Vfs::file_exists($dir) && !Api\Vfs::mkdir($dir, 0777, STREAM_MKDIR_RECURSIVE))
			{
				return false;
			}
			$name = Api\Vfs::basename($path);
			$target = $dir . '/' . $name;
			for($n = 1; Api\Vfs::file_exists($target) &&
				md5_file(Api\Vfs::PREFIX . $target) !== md5_file(Api\Vfs::PREFIX . $path); ++$n)
			{
				$target = $dir . '/' . preg_replace('/(\.[^.]+)?$/', "($n)\$1", $name, 1);
			}
			if (!Api\Vfs::file_exists($target) && !copy(Api\Vfs::PREFIX . $path, Api\Vfs::PREFIX . $target))
			{
				continue;
			}
			$replace[$match[0]] = $match[1] . $match[2] . Api\Framework::link(Api\Vfs::download_url($target)) . $match[2];
		}
		if (!$replace)
		{
			return false;
		}
		$course['course_info'] = strtr($course['course_info'], $replace);
		return true;
	}

	/**
	 * Vfs directory holding one material's own task attachments
	 *
	 * @param int $course_id
	 * @param int $video_id
	 * @return string
	 */
	public static function taskPath(int $course_id, int $video_id) : string
	{
		return '/apps/smallpart/' . $course_id . '/' . $video_id . '/all/task/';
	}

	/**
	 * Read a course's default-task attachments
	 *
	 * The course editor's upload widget is keyed by the vfs path, so the course has to carry the
	 * already uploaded files for them to be listed; without this it only ever shows what the
	 * current request just uploaded.
	 *
	 * @param int|array $course course_id or course array
	 * @return array $course with the attachments (possibly none) under their vfs path
	 */
	public function readCourseTaskAttachments($course)
	{
		if (!is_array($course))
		{
			$course = ['course_id' => $course];
		}
		$path = self::defaultTaskPath((int)$course['course_id']);
		$course[$path] = Api\Vfs::file_exists($path) ? Etemplate\Widget\Vfs::findAttachments($path) : [];

		return $course;
	}

	/**
	 * Read video incl. attachments
	 *
	 * Falls back to the course's default task (text and attachments) if the material has neither
	 * a task text nor attachments of its own. Having either one of its own fully replaces the default.
	 *
	 * The fallback is for *displaying* a material. Do not use it to fill an editor: the borrowed files
	 * are listed under the material's own upload path, but each one still carries its real vfs path in
	 * the course's default-task directory, so the upload widget's remove button would unlink the file
	 * from the course default - deleting it for every other material borrowing it too.
	 *
	 * @param int|array $video video_id or video array
	 * @param bool $default_fallback true: borrow the course's default task, false: only the material's own
	 * @return array
	 */
	public function readVideoAttachments($video, bool $default_fallback=true)
	{
		if (!is_array($video))
		{
			$video = $this->readVideo($video);
		}
		$upload_path = self::taskPath((int)$video['course_id'], (int)$video['video_id']);
		$has_attachments = Api\Vfs::file_exists($upload_path) && !empty($attachments = Etemplate\Widget\Vfs::findAttachments($upload_path));
		if ($has_attachments)
		{
			$video[$upload_path] = $attachments;
		}
		if ($default_fallback && empty($video['video_question']) && !$has_attachments &&
			($course = $this->so->read(['course_id' => $video['course_id']])) && !empty($course['default_task']))
		{
			$video['video_question'] = $course['default_task'];
			$default_path = self::defaultTaskPath((int)$video['course_id']);
			if (Api\Vfs::file_exists($default_path) && !empty($default_attachments = Etemplate\Widget\Vfs::findAttachments($default_path)))
			{
				$video[$upload_path] = $default_attachments;
			}
		}

		return $video;
	}

	/**
	 * Get filesystem path of a video
	 *
	 * Optionally create the directory, if it does not exist
	 *
	 * @param array $video array with values for keys
	 * @param boolean $create_dir =false true: create directory if not existing
	 * @return string
	 * @throws Api\Exception\WrongParameter
	 */
	function videoPath(array $video, $create_dir = false)
	{
		if (empty($video['video_hash'])) throw new Api\Exception\WrongParameter("Missing required value video_hash!");

		// stop possible pass-traversal
		if (basename($video['video_hash']) !== $video['video_hash']) throw new Api\Exception\WrongParameter("Invalid video_hash!");
		if (basename($video['video_type']) !== $video['video_type'])  throw new Api\Exception\WrongParameter("Invalid video_type!");

		if (empty($video['course_id']) || !((int)$video['course_id'] > 0))
		{
			throw new Api\Exception\WrongParameter("Missing required value course_id!");
		}
		$dir = $GLOBALS['egw_info']['server']['files_dir'] . '/' . self::APPNAME . '/Video/' . (int)$video['course_id'];

		if (!file_exists($dir) && (!$create_dir || !mkdir($dir, 0755, true)) || !is_dir($dir))
		{
			throw new Api\Exception\WrongParameter("Video directory '$dir' does not exist!");
		}
		return $dir . '/' . $video['video_hash'] . '.' . $video['video_type'];
	}

	/**
	 * Allowed MIME types
	 */
	const VIDEO_MIME_TYPES = '#(^|, )(video/(mp4|webm))|audio\/mpeg|(application/pdf)(, |$)#i';

	/**
	 * Add a video to a course
	 *
	 * @param int|array $course id or whole array
	 * @param string|array $upload upload array from et2_file widget or url of video
	 * @param string $question =null optional question
	 * @return array with video-data
	 * @throws Api\Exception\WrongParameter
	 * @throws Api\Exception\WrongUserinput
	 * @throws Api\Db\Exception
	 * @throws Api\Exception\NoPermission
	 */
	function addVideo($course, $upload, $question = '')
	{
		if(!$this->canUpload($course))
		{
			throw new Api\Exception\NoPermission();
		}
		$video = [
			'course_id' => is_array($course) ? $course['course_id'] : $course,
			'video_question'  => (string)$question,
			'video_published' => self::VIDEO_DRAFT,
		];

		if (!is_array($upload))
		{
			self::checkVideoURL($upload, $content_type);
			$video += [
				'video_name' => pathinfo(parse_url($upload, PHP_URL_PATH), PATHINFO_FILENAME),
				'video_type' => explode('/', $content_type)[1],
				'video_url' => $upload,
				'owner' => $this->isStaff($course) ? null : $GLOBALS['egw_info']['user']['account_id']
			];
		}
		else
		{
			if (!(preg_match(self::VIDEO_MIME_TYPES, $mime_type = $upload['type']) ||
				preg_match(self::VIDEO_MIME_TYPES, $mime_type = Api\MimeMagic::filename2mime($upload['name']))))
			{
				throw new Api\Exception\WrongUserinput(lang('Invalid type of video, please use mp4 or webm!'));
			}
			$video += [
				'video_name' => $upload['name'],
				'video_type' => explode('/', $mime_type)[1],
				'video_hash' => Api\Auth::randomstring(64),
				'owner' => $this->isStaff($course) ? null : $GLOBALS['egw_info']['user']['account_id']
			];
			if (!is_resource($upload['tmp_name']) ?
				!copy($upload['tmp_name'], $this->videoPath($video, true)) :
				(($fp=fopen($this->videoPath($video, true), 'w+')) ?
					stream_copy_to_stream($upload['tmp_name'], $fp) && fclose($fp) : false) === false)
			{
				throw new Api\Exception\WrongUserinput(lang("Failed to store uploaded video!"));
			}
			if (class_exists(VideoS3::class))
			{
				VideoS3::installJobs();
			}
		}
		$video['video_id'] = $this->so->updateVideo($video);
		$video['video_src'] = $this->videoSrc($video);

		$video_path = "/apps/smallpart/{$video['course_id']}/" . (int)$video['video_id'];
		if(!Vfs::file_exists($video_path))
		{
			Vfs::mkdir($video_path, 0755, true);
		}

		return $video;
	}

	/**
	 * @param int|array $video
	 * @param array $upload array with values for keys "tmp_name" (path or resource) and "type" (content-type)
	 * @return void
	 * @throws Api\Db\Exception
	 * @throws Api\Exception\NotFound
	 * @throws Api\Exception\WrongParameter
	 * @throws Api\Exception\WrongUserinput
	 */
	public function updateVideo($video, array $upload)
	{
		if (is_scalar($video) && !($video = $this->readVideo($video)))
		{
			throw new Api\Exception\NotFound();
		}
		$old_video_path = $video['video_hash'] ? $this->videoPath($video) : null;
		$old_video_hash = $video['video_hash'] ?? null;
		$type = explode('/', $upload['type'])[1];
		$video_path = $this->videoPath($video=[
			'video_type' => $type,
			'video_hash' => $video['video_hash']??Api\Auth::randomstring(64),
			'video_url' => null,
		]+$video, true);

		if (!is_resource($upload['tmp_name']) ? !copy($upload['tmp_name'], $video_path) :
			(($fp = fopen($video_path, 'w+')) ?
				stream_copy_to_stream($upload['tmp_name'], $fp) && fclose($fp) : false) === false ||
			!file_exists($video_path))
		{
			throw new Api\Exception\WrongUserinput(lang("Failed to store uploaded video!"));
		}
		$this->so->updateVideo($video);
		if (class_exists(VideoS3::class))
		{
			// video_hash is usually REUSED here, not regenerated - reset the sync state so the new
			// file content gets (re-)uploaded under the same key, regardless of whether it changed
			VideoS3::resetSyncState((int)$video['video_id']);
			VideoS3::installJobs();
		}
		if ($old_video_path && $old_video_path != $video_path && file_exists($old_video_path))
		{
			unlink($old_video_path);
			if (class_exists(VideoS3::class) && $old_video_hash && $old_video_hash !== $video['video_hash'])
			{
				// the hash changed (rare - eg. an external-URL-only video getting a real upload for
				// the first time): that old S3 object, if any, is now permanently orphaned
				VideoS3::deleteObjects($old_video_hash);
			}
		}
	}

	function addLivefeedback($course, $video)
	{
		if (!$this->isTeacher($course))
		{
			throw new Api\Exception\NoPermission();
		}
		$data = [
			'course_id' => $course,
			'video_id' => $video['video_id']
		];
		$this->so->saveLivefeedback($data);
	}

	/**
	 * Cache positive check video-url for some time
	 */
	const VIDEO_URL_CACHING = 43200;	// 12h
	/**
	 * User-Agent to use for checks, Panopto eg. gives 500, with standard PHP User-Agent ;)
	 */
	const CHECK_USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/87.0.4280.88 Safari/537.36';

	/**
	 * Regular expression to validate Youtube URL and extract video-id (last group)
	 */
	const YOUTUBE_PREG = '/^https:\/\/((www\.|m\.)?youtube(-nocookie)?\.com|youtu\.be)\/.*(?:\/|%3D|v=|vi=)([0-9A-z-_]{11})(?:[%#?&]|$)/m';

	/**
	 * Check mime-type and correctness of video URL (using a HEAD request)
	 *
	 * If Url has text/html content-type and $search_html > 0, we search the html for a video url.
	 *
	 * @param string $url
	 * @param string &$content_type=null on return content-type eg. "video/mp4" of returned url
	 * @param int $search_html=2 depth/levels of search for video-url in html content
	 * @return string url to use instead of $url
	 * @throws Api\Exception\WrongUserinput if video not accessible or wrong mime-type
	 */
	public static function checkVideoURL($url, &$content_type=null, $search_html=2)
	{
		if ($url[0] === '/') return $url;	// our demo video

		$cache_location = md5($url);
		if(($cached = Api\Cache::getInstance(__METHOD__, $cache_location)))
		{
			list($ret, $content_type) = $cached;
			return $ret;
		}
		if (!preg_match(Api\Etemplate\Widget\Url::URL_PREG, $url) || parse_url($url, PHP_URL_SCHEME) !== 'https')
		{
			throw new Api\Exception\WrongUserinput(lang('Only https URL supported!'));
		}
		// validate and parse a Youtube URL
		if (preg_match(self::YOUTUBE_PREG, $url, $matches))
		{
			$config = Api\Config::read(self::APPNAME);
			if (empty($config['youtube_videos']))
			{
				throw new Api\Exception\WrongUserinput(lang('YouTube videos are NOT enabled! To enable go to Admin > Applications > SmallPART > Site configuration'));
			}
			else
			{
				$youtube_url = $url;
				$youtube_id = array_pop($matches);
				// try reading the poster image to validate the id exits
				$url = "https://img.youtube.com/vi/$youtube_id/mqdefault.jpg";
			}
		}
		if (!($fd = fopen($url, 'rb', false, stream_context_create([
			'http' => [
				'method' => 'HEAD',
				'user_agent' => self::CHECK_USER_AGENT,
		]]))))
		{
			throw new Api\Exception\WrongUserinput(lang('Can NOT access the requested URL!'));
		}
		$metadata = stream_get_meta_data($fd);
		fclose($fd);

		if (isset($youtube_url))
		{
			$content_type = 'video/youtube';	// not really a content-type ;)
			$ret = $youtube_url;
		}
		else
		{
			$ret = $url;
			foreach ($metadata['wrapper_data'] as $header)
			{
				if (substr($header, 0, 5) === 'HTTP/' &&
					preg_match('|^HTTP/\d.\d (\d+)|', $header, $matches))
				{
					$headers = [$header];
					$status = $matches[1];
				}
				else
				{
					list($name, $value) = preg_split('/: */', $header, 2);
					$name = strtolower($name);
					if (isset($headers[$name]))
					{
						$headers[$name] .= ', ' . $value;
					}
					else
					{
						$headers[$name] = $value;
					}
					if ($status[0] === '3' && preg_match('/^Location: *(https.*)/i', $header, $matches))
					{
						$ret = $matches[1];
					}
				}
			}
			list($content_type) = explode(';', $headers['content-type']);
			if ($search_html > 0 && $content_type === 'text/html')
			{
				$ret = self::searchHtml4VideoUrl($ret, $content_type, $search_html - 1);
			}
			if (!isset($content_type) || !preg_match(self::VIDEO_MIME_TYPES, $content_type, $matches))
			{
				throw new Api\Exception\WrongUserinput(lang('Invalid type of video, please use mp4 or webm!'));
			}
			if (!empty($matches[2])) $content_type = $matches[2];
		}
		Api\Cache::setInstance(__METHOD__, $cache_location, [$ret, $content_type], self::VIDEO_URL_CACHING);
		return $ret;
	}

	/**
	 * Check to see if videos are complete
	 *
	 * @param string|string[] $video_id
	 * @param $account_id
	 * @param array $missing
	 * @return bool
	 */
	public function checkComplete($video_ids, $account_id = null, array &$missing = [])
	{
		$missing = $this->so->checkComplete($video_ids, $account_id);
		return count($missing) == 0;
	}

	/**
	 * Search html of given URL for a video-url
	 *
	 * @param string $url url with text/html content type
	 * @param string &$content_type=null on return changed content-type
	 * @param int $search_html depth/levels of search for video-url in html content
	 * @return string new video-url with $content_type set, or old $url if not video-url found
	 */
	public static function searchHtml4VideoUrl($url, &$content_type=null, $search_html=1)
	{
		if (($html = file_get_contents($url, false, stream_context_create([
				'http' => ['user_agent' => self::CHECK_USER_AGENT]
			]), 0, 65636)))
		{
			// html5 video source-tag
			if (preg_match_all('#<source.*\s(src|type)="([^"]+)".*\s(src|type)="([^"]+)".*/?>#i', $html, $matches, PREG_SET_ORDER))
			{
				foreach($matches as $set)
				{
					$u = strtolower($set[1]) === 'src' ? $set[2] : $set[4];
					if (!preg_match('#https?://#', $u))	// might be just path or relative path
					{
						$parts = parse_url($url);
						$u = $parts['scheme'].'://'.$parts['host'].(!empty($parts['port']) ? ':'.$parts['port'] : '').
							($u[0] !== '/' ? dirname($parts['path']).'/' : '').$u;
					}
					if (preg_match(self::VIDEO_MIME_TYPES, strtolower($set[1]) === 'type' ? $set[2] : $set[4]) &&
						preg_match('#^https://#', $u))
					{
						try {
							return self::checkVideoURL($u, $content_type, $search_html);
						}
						catch (Api\Exception\WrongUserinput $e) {
							// ignore exception and try next match
						}
					}
				}
			}
			// swivl.com e.g. https://cloud.swivl.com/v/29eba6e8d709a0be2659841310d9f1bd
			if (preg_match_all('/{"src":"(https:\/\/[^"]+)","type":"video\/mp4"}/i', $html, $matches, PREG_SET_ORDER))
			{
				foreach($matches as $set)
				{
					try {
						return self::checkVideoURL($set[1], $content_type, $search_html);
					}
					catch (Api\Exception\WrongUserinput $e) {
						// ignore exception and try next match
					}
				}
			}
			// some header meta-tags
			// see https://ogp.me/ for property="og:*"
			if (preg_match_all('#<meta (name="twitter:player:stream"|property="og:video"|property="og:url") content="(https://[^"]+)"#', $html, $matches))
			{
				foreach($matches[2] as $u)
				{
					try {
						return self::checkVideoURL($u, $content_type, $search_html);
					}
					catch (Api\Exception\WrongUserinput $e) {
						// ignore exception and try next match
					}
				}
			}
			// Seafile server URL containing javascript object with rawPath: '<url-with-unicode>',
			if (preg_match("/rawPath: *'([^']+)'/", $html, $matches))
			{
				try {
					return self::checkVideoURL(json_decode('"'.$matches[1].'"'), $content_type, $search_html);
				}
				catch (Api\Exception\WrongUserinput $e) {
					// ignore exception and try next match
				}
			}
		}
		return $url;
	}

	/**
	 * Completely remove a course and all associated information
	 *
	 * @param int|int[] $course_id
	 * @return false|void
	 * @throws Api\Db\Exception
	 * @throws Api\Exception
	 * @throws Api\Exception\NoPermission
	 * @throws Api\Exception\WrongParameter
	 * @throws Api\Json\Exception
	 */

	function deleteCourse($course_id)
	{
		foreach((array)$course_id as $id)
		{
			$course = [];
			if(!($course = $this->read(['course_id' => $id])))
			{
				continue;
			}
			if(!$this->isAdmin($course['course_id']))
			{
				throw new Api\Exception\NoPermission("Only admins are allowed to delete courses!");
			}

			foreach($course['videos'] as $video)
			{
				$this->deleteVideo($video, true);
			}
			if(!$this->so->deleteCourse((int)$course['course_id']))
			{
				throw new Api\Db\Exception(lang('Error deleting course!'));
			}

			// Remove config
			Api\Config::save_value('course:' . (int)$course['course_id'], null, self::APPNAME);

			// Remove preferences
			$preferences = new Api\Preferences($this->user);
			$preferences->read();
			$preferences->delete_preference(self::APPNAME, '/^course_' . $course['course_id'] . '_/', null);

			// Clean VFS
			if(!Link::delete_attached(self::APPNAME, $course['course_id']))
			{
				throw new Api\Exception(lang('Error deleting course!'));
			}
			// push deleted courses
			$this->pushAll((int)$course['course_id'], 'delete', []);
		}
	}

	/**
	 * Delete a video
	 *
	 * @param array $video values for keys video_id and optional course_id, video_hash and video_owner
	 * @param boolean $confirm_delete_comments =false true: to delete video, event if it has comments
	 * @throws Api\Exception\WrongParameter
	 * @throws Api\Exception\NoPermission
	 */
	function deleteVideo(array $video, $confirm_delete_comments = false)
	{
		if (empty($video['video_id'])) throw new Api\Exception\WrongParameter("Missing required value video_id");
		if (empty($video['course_id']) || empty($video['video_hash']))
		{
			$videos = $this->so->listVideos(['video_id' => $video['video_id'], 'course_id' => $video['course_id']], false);
			if (!$videos || !isset($videos[$video['video_id']]))
			{
				throw new Api\Exception\WrongParameter("Video #$video[video_id] not found!");
			}
			$video = $videos[$video['video_id']];
		}
		if(!$this->isTeacher($video['course_id']) && $video['owner'] != $GLOBALS['egw_info']['user']['account_id'])
		{
			throw new Api\Exception\NoPermission();
		}
		// do we need to check if video has comments or answers, or just delete them
		if (!$confirm_delete_comments)
		{
			$comments = $this->so->listComments(['video_id' => $video['video_id']]);
			$answers = Overlay::countAnswers($video['video_id']);
			if ($comments || $answers)
			{
				throw new Api\Exception\WrongParameter(lang('This video has %1 comments and %2 answers! Click on delete again to really delete it.',
					count($comments), $answers));
			}
		}
		if (!empty($video['video_hash']) && empty($video['video_url']))
		{
			try {
				unlink($this->videoPath($video));
			}
			catch (\Exception $e) {
				// ignore exception, if video-directory does not exist (eg. broken import)
			}
			if (class_exists(VideoS3::class))
			{
				VideoS3::deleteObjects($video['video_hash']);
			}
		}
		// delete overlay
		Overlay::delete(['course_id' => (int)$video['course_id'], 'video_id' => (int)$video['video_id']]);

		$this->so->deleteVideo($video['video_id']);

		// we push deleting a video as course-update, not delete, as course still exists!
		$this->pushCourse((int)$video['course_id']);
	}

	/**
	 * Comment visibility settings
	 *
	 * Staff (Admins, teachers, tutors) always get all comments and all replies.  Comment visibility
	 * only affects what students can see.  Comment reply visibility matches comment visibility.
	 */
	/**
	 * Show all comments to students, admins/teachers always get them all
	 */
	const COMMENTS_SHOW_ALL = 0;
	/**
	 * Hide comments of other students, staff comments & replies still visible
	 */
	const COMMENTS_HIDE_OTHER_STUDENTS = 1;
	/**
	 * Hide comments of the owner / staff
	 */
	const COMMENTS_HIDE_TEACHERS = 2;
	/**
	 * Show only own comments, not even teachers
	 */
	const COMMENTS_SHOW_OWN = 3;
	/**
	 * Show everything withing the group plus staff
	 */
	const COMMENTS_GROUP = 6;
	/**
	 * Show comments within the group, but hide teachers / staff
	 */
	const COMMENTS_GROUP_HIDE_TEACHERS = 7;

	/**
	 * Forbid students to comment, only list comments of teachers / staff
	 */
	const COMMENTS_FORBIDDEN_BY_STUDENTS = 4;

	/**
	 * Disable comments, eg. for tests
	 */
	const COMMENTS_DISABLED = 5;

	/**
	 * Simulated live session, superseded by the video_livefeedback_simulated column
	 *
	 * Only kept so data predating the 26.1.002 migration (and imports carrying the old value)
	 * can still be recognised instead of being read as an unknown comment-visibility option.
	 *
	 * @deprecated use $video['video_livefeedback_simulated']
	 */
	const COMMENTS_SIMULATED_LIVE_SESSION = 8;

	/**
	 * Video only visible to course-owner and -admins
	 */
	const VIDEO_DRAFT = 0;
	/**
	 * Video is published / fully available during video_published_start and _end (if set, if not unconditional)
	 */
	const VIDEO_PUBLISHED = 1;
	/**
	 * Video is published / fully available as long as video_precondition tests are finished
	 */
	const VIDEO_PUBLISHED_PREREQUISITE = 4;

	/**
	 * Video / test is unavailable for non-admins eg. for scoring
	 */
	const VIDEO_UNAVAILABLE = 2;
	/**
	 * Video is readonly eg. to allow students to check their scores, no changes allowed
	 */
	const VIDEO_READONLY = 3;
	/**
	 * Video is just a target for a video-question, not listed to students and only accessible, when answered the question accordingly
	 */
	const VIDEO_TARGET = 5;

	/**
	 * Display test instead of comments
	 */
	const TEST_DISPLAY_COMMENTS = 0;
	/**
	 * Display test as (movable) dialog
	 */
	const TEST_DISPLAY_DIALOG = 1;
	/**
	 * Display test as overlay on the video
	 */
	const TEST_DISPLAY_VIDEO = 2;
	/**
	 * Display all test questions as permanent list
	 */
	const TEST_DISPLAY_LIST = 3;

	/**
	 * Allow to pause the test
	 */
	const TEST_OPTION_ALLOW_PAUSE = 1;
	/**
	 * Forbid to seek the video
	 */
	const TEST_OPTION_FORBID_SEEK = 2;
	/**
	 * Allow only free (textual) comments
	 */
	const TEST_OPTION_FREE_COMMENT_ONLY = 4;
	/**
	 * Allow readonly access to video after student finished test incl. teacher comments
	 */
	const TEST_OPTION_VIDEO_READONLY_AFTER_TEST = 8;
	/**
	 * Replace the category of teacher comments with FreeComment
	 */
	const TEST_OPTION_TEACHER_FREE_COMMENT = 16;
	/**
	 * Hide the text of the teacher comments
	 */
	const TEST_OPTION_HIDE_TEACHER_COMMENT_TEXT = 32;

	/**
	 * Question can be skiped
	 */
	const QUESTION_SKIPABLE = 0;
	/**
	 * Question is required, must NOT be skiped
	 */
	const QUESTION_REQUIRED = 1;
	/**
	 * Question is timed, must be answered in given time
	 */
	const QUESTION_TIMED = 2;

	/**
	 * List comments of given video chronological
	 *
	 * @param ?int $video_id or null for comments of all videos
	 * @param array $where =[] further query parts eg.
	 * @param ?int $overwrite_video_options =null overwrite current video option(s) used eg. for disallowing students to export other students comments
	 * @return array comment_id => array of data pairs
	 * @throws Api\Exception\NoPermission
	 * @throws Api\Exception\WrongParameter
	 */
	public function listComments($video_id, array $where = [], $overwrite_video_options=null)
	{
		// ACL check
		if (!empty($video_id) && !($video = $this->readVideo($video_id)) ||
			!($course = $this->read($video['course_id'] ?: $where['course_id'])))
		{
			throw new Api\Exception\WrongParameter("Video #$video_id not found!");
		}
		$staff = array_keys($this->so->participants($course['course_id'], true, true, self::ROLE_TUTOR));

		if ($this->isTutor($course))
		{
			// no comment filter for course-admin / teacher
		}
		elseif ($this->isParticipant($course))
		{
			// students: the comment visibility is a video option, so they need to name the video
			if (empty($video))
			{
				throw new Api\Exception\NoPermission();
			}
			if (in_array($overwrite_video_options ?? $video['video_options'], [self::COMMENTS_GROUP, self::COMMENTS_GROUP_HIDE_TEACHERS]))
			{
				$participants = $this->so->participants($course['course_id'], true);
				$staff = array_keys(array_filter($participants, static function($participant)
				{
					return $participant['participant_role'] != self::ROLE_STUDENT;
				}));
				$group = $participants[$this->user]['participant_group'];
				$groupmembers = array_keys(array_filter($participants, static function($participant) use ($group)
				{
					return $participant['participant_group'] == $group && $participant['participant_role'] == self::ROLE_STUDENT;
				}));
			}
			else
			{
				$staff = array_keys($this->so->participants($course['course_id'], true, true, self::ROLE_TUTOR));
				$groupmembers = [];
			}
			$where = array_merge($where, $this->videoOptionsFilter(
				$overwrite_video_options ?? $video['video_options'],
				$staff, $allowed, $deny, $groupmembers));
		}
		else
		{
			throw new Api\Exception\NoPermission();
		}
		if (!empty($video_id)) $where['video_id'] = $video_id;

		$comments = $this->so->listComments($where);
		$testRunning = null;
		if(!empty($video))
		{
			$testRunning = $this->testRunning($video);
		}
		// add account_lid of commenter & comment category type
		foreach($comments as &$comment)
		{
			$comment['account_lid'] = Api\Accounts::id2name($comment['account_id']);
			// whether the commenter is (or was, at read-time) staff of the course, to show a teacher-icon
			$comment['comment_is_staff'] = in_array($comment['account_id'], $staff);
			// if we have only free comments, don't show its cat
			if ($video['video_test_options'] & Bo::TEST_OPTION_FREE_COMMENT_ONLY)
			{
				unset($comment['comment_cat']);
				$comment['comment_cat_type'] = 'free';
			}
			else
			{
				$cat = array_find($course['cats'], static function ($cat) use ($comment)
				{
					return $cat['cat_id'] == $comment['comment_cat'];
				});
				$comment['comment_cat_type'] = $cat['type'];
			}
			if($testRunning === true || !$video && $this->testRunning($comment['video_id']) == true)
			{
				// If we're showing all teacher comments as free, override the category
				if($video['video_test_options'] & Bo::TEST_OPTION_TEACHER_FREE_COMMENT && in_array($comment['account_id'], $staff))
				{
					$comment['comment_cat'] = 'free';
				}
				// If we're hiding the text of the teacher comments, override the text
				if($video['video_test_options'] & Bo::TEST_OPTION_HIDE_TEACHER_COMMENT_TEXT && in_array($comment['account_id'], $staff))
				{
					$comment['comment_added'] = [];
				}
			}
		}

		// if we filter comments, we also need to filter re-tweets
		self::filterRetweets($comments, $allowed, $deny);

		return $comments;
	}

	/**
	 * Filter re-tweets by allowed or denied users
	 *
	 * @param array& $comments
	 * @param ?int[] $allowed
	 * @param ?bool $deny =null
	 */
	protected static function filterRetweets(array &$comments, ?array $allowed=null, ?bool $deny=null)
	{
		if (!isset($allowed))
		{
			return;	// nothing to do
		}
		foreach($comments as &$comment)
		{
			$comment_count = count($comment['comment_added']);
			for($i = 1; $i < $comment_count; $i += 2)
			{
				// if the re-tweet is NOT from an allowed user, remove it
				$from = $comment['comment_added'][$i];
				if (isset($allowed) && in_array($from, $allowed) === $deny)
				{
					unset($comment['comment_added'][$i], $comment['comment_added'][$i + 1]);
				}
			}
			$comment['comment_added'] = array_values($comment['comment_added']);
		}
	}

	/**
	 * Filter to list comments based on video-options
	 *
	 * @param int $video_options self::COMMENTS_*
	 * @param int|int[] $staff course-admin / teacher
	 * @param ?int[] &$allowed array with $not allowed account_id or null
	 * @param bool &$deny =null true: negate above condition
	 * @param ?int[] $groupmembers of current user
	 * @return array
	 */
	protected function videoOptionsFilter($video_options, $staff, array &$allowed=null, bool &$deny = null, array $groupmembers=[])
	{
		$filter = [];
		$allowed = null;
		$deny = false;
		switch ($video_options)
		{
			default:
			case self::COMMENTS_SHOW_ALL:
				break;
			case self::COMMENTS_GROUP:
				$filter['account_id'] = $allowed = array_merge($groupmembers, $staff);
				break;
			case self::COMMENTS_GROUP_HIDE_TEACHERS:
				$filter['account_id'] = $allowed = $groupmembers;
				break;
			case self::COMMENTS_HIDE_TEACHERS:
				$filter[] = Api\Db\SqlFragment::raw($GLOBALS['egw']->db->expression(So::COMMENTS_TABLE, 'NOT ', [So::COMMENTS_TABLE . '.account_id' => $staff]));
				$deny = true;
				$allowed = (array)$staff;
				break;
			case self::COMMENTS_HIDE_OTHER_STUDENTS:
				$filter['account_id'] = $allowed = array_unique(array_merge((array)$this->user, (array)$staff));
				break;
			case self::COMMENTS_SHOW_OWN:
				if (!in_array($this->user, $staff))
				{
					$filter['account_id'] = $allowed = (array)$this->user;
				}
				break;
			case self::COMMENTS_DISABLED:
				$filter[] = Api\Db\SqlFragment::raw('1=0');
				$allowed = [];
				break;
			case self::COMMENTS_FORBIDDEN_BY_STUDENTS:
				$filter['account_id'] = $allowed = (array)$staff;
				break;
		}
		return $filter;
	}

	/**
	 * Save a comment
	 *
	 * ACL:
	 * - participants can add new comments
	 * - owner of comment can edit it
	 * - participants can retweet (account_id and comment_id stay unchanged!)
	 *
	 * History:
	 * - seems to only account for main comment, not retweets
	 *
	 * Retweet:
	 * - account_id and comment is added after original text in comment_added area
	 *
	 * @param array $comment values for keys "course_id", "video_id", "account_id", ...
	 * @param bool $ignore_acl=false true: no acl check, eg. for import
	 * @param bool|string $push True to push, false to skip push, or string to push with that as update type
	 * @return int comment_id
	 * @throws Api\Exception\NoPermission
	 * @throws Api\Exception\NotFound
	 * @throws Api\Exception\WrongParameter
	 */
	public function saveComment(array $comment, bool $ignore_acl = false, bool|string $push = true)
	{
		// check required parameters
		if (empty($comment['course_id']) || empty($comment['video_id']))
		{
			throw new Api\Exception\WrongParameter("Missing course_id or video_id values!");
		}
		if(empty($comment['action']))
		{
			throw new Api\Exception\WrongParameter("Missing action or text values!");
		}
		// check ACL, need to be a participants to comment AND video need to be full accessible (not just  "readonly")
		if (!$ignore_acl && (!$this->isParticipant($comment['course_id']) || $this->videoAccessible($comment['video_id']) !== true))
		{
			throw new Api\Exception\NoPermission();
		}
		// new comments allowed by every participant
		if (empty($comment['comment_id']))
		{
			$video = $this->readVideo($comment['video_id']);
			// the course_id given has to really be the one the video belongs to, not just any
			// course the user happens to also be a participant of
			if (!$video || (string)$video['course_id'] !== (string)$comment['course_id'])
			{
				throw new Api\Exception\NoPermission();
			}
			// check students are allowed to comment
			if ($video['video_options'] == self::COMMENTS_FORBIDDEN_BY_STUDENTS &&
			    !$this->isTutor($comment['course_id']))
			{
				throw new Api\Exception\NoPermission();
			}
			$comment['account_id'] = $this->user;
			$comment['action'] = 'add';
		}
		else
		{
			if(!($old = $this->so->listComments(['comment_id' => $comment['comment_id']])) ||
				!($old = $old[$comment['comment_id']]))
			{
				throw new Api\Exception\NotFound("Comment #$comment[comment_id] of course #$comment[course_id] and video #$comment[video_id] not found!");
			}
			// make sure the comment really belongs to the given course and video
			if ((string)$old['course_id'] !== (string)$comment['course_id'] || (string)$old['video_id'] !== (string)$comment['video_id'])
			{
				throw new Api\Exception\NoPermission();
			}
			// only teacher and comment-writer is allowed to edit, everyone to retweet or edit their own comments & replies
			if(!($this->isTeacher($old) || $old['account_id'] == $this->user ||
				$comment['action'] === 'retweet' ||
				($comment['action'] === 'reply_edit' && is_int($comment['index']) && $comment['index'] >= 1 &&
					array_key_exists($comment['index'], (array)$old['comment_added']) &&
					array_key_exists($comment['index'] - 1, (array)$old['comment_added']) &&
					$old['comment_added'][$comment['index'] - 1] == $this->user)
			))
			{
				throw new Api\Exception\NoPermission();
			}
		}
		// build data to save based on old data, action, new text, color and markings (dont trust client-side)
		$to_save = $old;
		if(!$to_save['account_lid'] && $to_save['account_id'])
		{
			$to_save['account_lid'] = Api\Accounts::id2name($to_save['account_id']);
		}
		switch ($comment['action'])
		{
			case 'add':
				$to_save = [
					'course_id' => $comment['course_id'],
					'video_id' => $comment['video_id'],
					'account_id' => $this->user,
					'comment_added' => [$comment['text']],
					'comment_starttime' => round($comment['comment_starttime']),
					'comment_stoptime' => round($comment['comment_stoptime']) ?: round($comment['comment_starttime']),
					'comment_color' => $comment['comment_color'],
					'comment_marked' => $comment['comment_marked'],
					'comment_deleted' => 0,
					'comment_created' => new Api\DateTime('now'),
					'comment_cat' => $comment['comment_cat']
				];
				break;

			case 'edit':
				$to_save['comment_added'] = array_merge([$comment['text']], array_slice($old['comment_added'], 1));
				if (!isset($to_save['comment_history'])) $to_save['comment_history'] = [];
				array_unshift($to_save['comment_history'], $old['comment_added'][0]);
				$to_save['comment_color'] = $comment['comment_color'];
				$to_save['comment_marked'] = $comment['comment_marked'];
				$to_save['comment_starttime'] = $comment['comment_starttime'];
				$to_save['comment_stoptime'] = $comment['comment_stoptime'];
				$to_save['comment_cat'] = $comment['comment_cat'];
				break;

			case 'retweet':
				$to_save['comment_added'] = $old['comment_added'];
				$to_save['comment_added'][] = $this->user;
				$to_save['comment_added'][] = $comment['text'];
				break;
			case 'reply_edit':
				$to_save['comment_added'][$comment['index']] = $comment['reply'];
				$comment['action'] = 'edit';
				break;

			default:
				throw new Api\Exception\WrongParameter("Invalid action '$comment[action]!");
		}
		if(($to_save['comment_id'] = (string)$this->so->saveComment($to_save)) && $push)
		{
			$this->pushComment($to_save, is_string($push) ? $push : $comment['action']);
			$this->notifyComment($to_save, $comment['action']);
		}
		return $to_save['comment_id'];
	}

	/**
	 * Notify interested users of a comment
	 *
	 * @param array $comment
	 * @param string $action
	 * @return void
	 */
	protected function notifyComment(array $comment, string $action)
	{

		if(!$GLOBALS['egw_info']['apps']['notifications']['enabled'])
		{
			// Notifications not enabled
			return;
		}
		$video = $this->readVideo($comment['video_id']);

		// Get interested users
		$participants = $this->so->participants($comment['course_id'], true, null, 0, null);
		// Only interested users
		$receivers = array_keys(array_filter($participants, function ($participant)
		{
			return $participant['notify'] && $participant['account_id'] != $this->user;
		}));

		$sender = $this->user;

		// Get notification data
		$subject = lang("%1 commented on %2: %3 at %4",
						static::participantName($participants[$sender] ?: ['account_id' => $sender], false),
						$this->link_title($video['course_id']) . ' / ' . $video['video_name'],
						substr($comment['comment_added'][0], 0, 20) . (strlen($comment['comment_added'][0]) > 20 ? '...' : ''),
						Api\DateTime::to($comment['comment_updated'], '')
		);
		$message = static::participantName($participants[$comment['account_id']] ?? [], false) . ":\n" . $comment['comment_added'][0];
		if(count($comment['comment_added']) > 1)
		{
			$message .= "\n";
			$message .= count($comment['comment_added']) > 3 ? " ...\n" : '';
			$reply = array_pop($comment['comment_added']);
			$sender = array_pop($comment['comment_added']);
			$message .= static::participantName($participants[$sender], false) . ": " . $reply;
		}
		$link = array(
			'text'  => $video['video_name'],
			'app'   => 'smallpart-video',
			'id'    => $comment['video_id'],
			'view'  => Api\Link::get_registry('smallpart_video', 'view'),
			'popup' => Api\Link::is_popup('smallpart_video', 'view'),
		);
		// send via notification_app
		try
		{
			$class = notifications::class;
			$notification = new $class();
			$notification->set_receivers($receivers);
			$notification->set_message($message, 'plain');
			$notification->set_sender($sender);
			$notification->set_subject($subject);
			$notification->set_links(array($link));
			$notification->set_popupdata($link['app'] ?? $this->app, $link, $link['id'] ?? null);

			// run immediately during async service, as sending mail with Horde fails, if PHP is already in shutdown
			// (json requests take care of that by calling Egw::__desctruct() explicit before it's regular triggered)
			$run = isset($GLOBALS['egw_info']['flags']['async-service']) ? 'call_user_func_array' : Api\Egw::class . '::on_shutdown';
			$run(static function ($notification)
			{
				$notification->send();

			}, [$notification]);
		}
		catch (\Throwable $e)
		{
		}
	}

	/**
	 * Push comment to online participants
	 *
	 * @param array $comment
	 * @param string $action "add", "edit" or "retweet"
	 *
	 * @throws Api\Exception\WrongParameter
	 * @throws Api\Json\Exception
	 */
	protected function pushComment(array $comment, string $action)
	{
		if(Api\Json\Push::onlyFallback() ||
			!($course = $this->so->read(['course_id' => $comment['course_id']])) ||    // so->read for no ACL check and no participants, videos, ...
			!($video = $this->readVideo($comment['video_id'])))
		{
			return;
		}

		// Include attachments
		$upload_path = '/apps/smallpart/' . (int)$comment['course_id'] . '/' . (int)$comment['video_id'] . '/' . $comment['account_lid'] . '/comments/' . (int)$comment['comment_id'] . '/';
		if(!empty($attachments = Etemplate\Widget\Vfs::findAttachments($upload_path)))
		{
			$comment[$upload_path] = $attachments;
			$comment['class'] .= ' commentAttachments';
		}

		$required_role = $this->videoAccessible($video, $is_admin, false, $error_msg, true) ?
			self::ROLE_STUDENT : self::ROLE_TUTOR;

		// if comments are not visible to everyone, we need to further filter to whom we push them
		// Staff always see comments & replies
		$staff = array_keys($this->so->participants($course['course_id'], true, true, self::ROLE_TUTOR));
		$cat = $this->readCategories($course['course_id'], true)[$comment['comment_cat']] ?? [];
		// same flag Bo::readComments() sets, so the staff icon shows on pushed comments for every recipient
		$comment['comment_is_staff'] = in_array($comment['account_id'], $staff);

		$this->pushOnline($staff,
						  $comment['course_id'] . ':' . $comment['video_id'] . ':' . $comment['comment_id'],
						  $action, $comment + [
				// send some extra data to show a message, even if video is not loaded
				'course_name' => $course['course_name'],
				'video_name'  => $video['video_name'],
				// Need category type for proper display of special categories
				'comment_cat_type' => $cat['type'],
			],            $required_role
		);

		// Send filtered comments & replies (students)
		$needToDeny = false;
		$students = [];

		// we also need to filter re-tweets
		$unfiltered = $comment;
		$comments = [&$comment];

		switch($video['video_options'])
		{
			case self::COMMENTS_FORBIDDEN_BY_STUDENTS:
				return;
			default:
			case self::COMMENTS_SHOW_ALL:
			$students = $this->participantsOnline($course['course_id'], self::ROLE_STUDENT);
				break;

			case self::COMMENTS_GROUP_HIDE_TEACHERS:
				if($this->isTutor($course))
				{
					return;
				}
			// fall through
			case self::COMMENTS_GROUP:
				$group = $this->so->participants($course['course_id'], $comment['account_id'], true, $required_role)
						 [$comment['account_id']]['participant_group'];
				if(!$group && in_array($comment['account_id'], $staff))
				{
					// [Reply on] Comment by staff, everyone needs to see just the replies from their group
					$grouped_accounts = [];
					foreach($this->so->participants($course['course_id'], false, true, $required_role) as $entry)
					{
						// Skip staff
						if(in_array($entry['account_id'], $staff))
						{
							continue;
						}
						$grouped_accounts[$entry['participant_group'] ?? 0][] = $entry['account_id'];
					}
					// If it's a student reply, we only need to notify their group not everyone
					if(!in_array($this->user, $staff))
					{
						$group = $this->so->participants($course['course_id'], $this->user, true, $required_role)
								 [$this->user]['participant_group'];
						$grouped_accounts = array($group => $grouped_accounts[$group]);
					}
					foreach($grouped_accounts as $group => $accounts)
					{
						$comment = $unfiltered;
						$comments = [&$comment];

						// If teachers aren't hidden, include their replies
						$reply_filter = $video['video_options'] == self::COMMENTS_GROUP ? array_merge($staff, $accounts) : $accounts;

						// Filter replies
						self::filterRetweets($comments, $reply_filter, false);
						$this->pushOnline($accounts,
										  $comment['course_id'] . ':' . $comment['video_id'] . ':' . $comment['comment_id'],
										  $action, $comment + [
								// send some extra data to show a message, even if video is not loaded
								'course_name' => $course['course_name'],
								'video_name'  => $video['video_name'],
								// only push comments of published videos to students
							],            $required_role
						);
					}
					return;
				}

				// use 0 not null, for students without group, to not treat them as teachers and push to everyone
				elseif($group === null && !$this->isTutor($course))
				{
					$group = 0;
				}
				$students = $this->participantsOnline($course['course_id'], $required_role, $group, $video['video_options'] == self::COMMENTS_GROUP);
				self::filterRetweets($comments, $students, false);
				break;

			case self::COMMENTS_HIDE_OTHER_STUDENTS:
				$students = [];
				if(!in_array($comment['account_id'], $staff))
				{
					$students[] = $comment['account_id'];
				}
				if(in_array($comment['account_id'], $staff) && in_array($this->user, $staff))
				{
					// Staff comment or staff reply to staff comment, all students need to see it
					$students = array_diff($this->participantsOnline($course['course_id'], $required_role, null, false), $staff);
				}
				elseif(!in_array($this->user, $staff))
				{
					// Own comment
					$students[] = $this->user;
				}
				$students = array_unique($students);

				foreach($students as $student)
				{
					$comment = $unfiltered;
					$comments = [&$comment];
					self::filterRetweets($comments, array_merge($staff, [$student]), false);
					$this->pushOnline([$student],
									  $comment['course_id'] . ':' . $comment['video_id'] . ':' . $comment['comment_id'],
									  $action, $comment + [
							// send some extra data to show a message, even if video is not loaded
							'course_name' => $course['course_name'],
							'video_name'  => $video['video_name'],
							// only push comments of published videos to students
						],            $required_role
					);
				}
				return;

			case self::COMMENTS_HIDE_TEACHERS:
				// push teacher comments only to teachers
				if(in_array($comment['account_id'], $staff))
				{
					return;
				}
				$students = $this->participantsOnline($course['course_id'], $required_role);
				self::filterRetweets($comments, $staff, true);
				break;

			case self::COMMENTS_SHOW_OWN:    // show students only their own comments
				// for student allow only own comments
				$students = (array)$this->user;
				self::filterRetweets($comments, $students, false);
				break;
		}

		// hide other students and comment from staff --> send everyone (deny no one)
		if($video['video_options'] == self::COMMENTS_HIDE_OTHER_STUDENTS && in_array($comment['account_id'], $staff))
		{
			$needToDeny = true;
			$users = [];    // all = deny no one
		}

		// for show students only their own push to staff and current user
		if($video['video_options'] == self::COMMENTS_SHOW_OWN && !in_array($comment['account_id'], $staff))
		{
			$needToDeny = false;
			$users = $staff;
			$users[] = $this->user;
		}

		if($needToDeny)
		{
			$participants = $this->participantsOnline($course['course_id'], $required_role);
			$users = array_diff($participants, $users);
		}
		// always add current user, as we won't refresh otherwise
		// (though there's something wrong if they're not in the list already)
		if(!in_array($this->user, $students))
		{
			$students[] = $this->user;
		}
		// We already did staff, don't double-push
		$students = array_diff($students, $staff);
		if(count($students) == 0)
		{
			return;
		}

		$this->pushOnline($students,
			$comment['course_id'] . ':' . $comment['video_id'] . ':' . $comment['comment_id'],
			$action, $comment + [
				// send some extra data to show a message, even if video is not loaded
				'course_name' => $course['course_name'],
				'video_name' => $video['video_name'],
				// only push comments of published videos to students
			], $required_role);
	}

	/**
	 * Push changed participants of a course to client-side
	 *
	 * We need to push different data for staff and students!
	 *
	 * @param int $course_id
	 * @param string $type "add", "update"
	 * @param array $participants of array with values for keys account_id, participant_(role|group)
	 * @param ?bool $to_staff null: to both, true: only staff, false: only students
	 * @throws Api\Exception\NotFound
	 * @throws Api\Exception\WrongParameter
	 */
	protected function pushParticipants(int $course_id, string $type, array $participants, ?bool $to_staff=null)
	{
		if (!isset($to_staff))
		{
			$this->pushParticipants($course_id, $type, $participants, true);
		}
		$data = array_values(array_map(static function($participant) use ($to_staff)
			{
				return self::participantClientside($participant, (bool)$to_staff);
			}, $participants));

		if ($to_staff)
		{
			$this->pushOnline($course_id, $course_id.':P', $type, $data, self::ROLE_TUTOR);
		}
		else
		{
			$this->pushOnline(array_keys(array_filter($this->so->participants($course_id, true),
				static function($participant)
				{
					return $participant['participant_role'] == 0;
				})), $course_id.':P', $type, $data);
		}
	}

	/**
	 * Push course updates to online participants
	 * @param array|int $course int course_id or whole course-array
	 * @param string $type
	 * @param ?bool $to_staff null: to both, true: only staff, false: only students
	 */
	protected function pushCourse($course, string $type="update", ?bool $to_staff=null)
	{
		if (!is_array($course) && !($course = $this->read($course)))
		{
			throw new \InvalidArgumentException();
		}
		if (!isset($to_staff))
		{
			$this->pushCourse($course, $type, true);
		}
		// student (not staff) remove eg. draft videos not shown to participants
		if (!$to_staff)
		{
			foreach($course['videos'] as $n => &$video)
			{
				// hide draft videos from students
				if (!is_array($video) || $video['video_published'] == self::VIDEO_DRAFT)
				{
					unset($course['videos'][$n]);
				}
			}
			$users = array_filter(array_map(static function($participant)
			{
				return is_array($participant) && $participant['participant_role'] == self::ROLE_STUDENT ? (int)$participant['account_id'] : false;
			}, $course['participants']));
		}
		else
		{
			$users = array_filter(array_map(static function($participant)
			{
				return is_array($participant) && $participant['participant_role'] != self::ROLE_STUDENT ? (int)$participant['account_id'] : false;
			}, $course['participants']));
		}
		// remove stuff not meant / needed for client-side and participant handled separate
		unset($course['course_password'], $course['course_secret'], $course['participants']);

		// send video-labels separate
		$videos = $course['videos'];
		$course['video_labels'] = $course['videos'] = [];
		foreach($videos as $n => &$video)
		{
			if (!is_array($video)) continue;

			$course['video_labels'][$video['video_id']] = self::videoLabel($video);
			$video['status'] = self::videoStatus($video);

			// only send certain attributes from accessible videos
			if ($this->videoAccessible($video, $is_admin, true,$video['error_msg'], !$to_staff) !== false)
			{
				// add summery for start-page
				if ($video['video_test_duration'] || $video['video_test_display'] == self::TEST_DISPLAY_LIST)
				{
					$video['summary'] = Overlay::summary($video);
				}
				// only send given attributes
				$course['videos'][$video['video_id']] = array_intersect_key($video,
					array_flip(['video_src', 'video_options', 'video_livefeedback_simulated', 'video_question',
						'video_test_duration', 'video_test_options',
						'video_test_display', 'video_published', 'video_published_start', 'video_published_end', 'video_name',
						'video_type', 'summary', 'accessible', 'status', 'error_msg', 'mime_type']));
			}
		}
		asort($course['video_labels'], SORT_STRING|SORT_FLAG_CASE|SORT_ASC);
		$course['video_labels'] = array_map(static function($value, $label)
		{
			return ['value' => $value, 'label' => $label];
		}, array_keys($course['video_labels']), array_values($course['video_labels']));

		$this->pushOnline($users, (int)$course['course_id'], $type, $course);
	}

	/**
	 * Push given data to all participants currently online
	 *
	 * @param int|int[] $users_or_course_id course_id for all participants (taking $required_role into account) or explicit array of account_id(s)
	 * @param int|string $id push-id eg. "$course_id:$video_id:$comment_id"
	 * @param string $type "add", "update", "edit", "retweet", ...
	 * @param array $data
	 * @param int $required_role=0 required ACL/role eg. Bo::ROLE_TUTOR, only if $users is a course_id!!!
	 * @param bool $on_shutdown =true false: send direct, true: send after response to client
	 * @throws Api\Json\Exception
	 */
	public function pushOnline($users_or_course_id, $id, string $type, array $data, int $required_role=Bo::ROLE_STUDENT, bool $on_shutdown=true)
	{
		if (!$this->push_enabled)
		{
			return;
		}
		if ($on_shutdown)
		{
			Api\Egw::on_shutdown([$this, __FUNCTION__], [$users_or_course_id, $id, $type, $data, $required_role, false]);
			return;
		}
		if (($online = $this->participantsOnline($users_or_course_id, $required_role)))
		{
			$push = new Api\Json\Push($online);
			$push->apply("egw.push", [[
				'app'   => self::APPNAME,
				'id'    => $id,
				'type'  => $type,
				'acl'   => $data,
				'account_id' => $GLOBALS['egw_info']['user']['account_id'],
			]]);
		}
	}

	/**
	 * Return account_id of participants of a course who are currently online
	 *
	 * @param int|int[] $users_or_course_id course_id for all participants (taking $required_role into account) or explicit array of account_id(s)
	 * @param int $required_role=0 required ACL/role eg. Bo::ROLE_TUTOR, only if $users is a course_id!!!
	 * @param ?int $group return only given group, use 0 for students without a group, requires course-id given!
	 * @param bool $staff =true include staff or not
	 * @return int[]
	 */
	public function participantsOnline($users_or_course_id, int $required_role=Bo::ROLE_STUDENT, ?int $group=null, bool $staff=true)
	{
		// get participants meeting required ACL/role
		if (!is_array($users_or_course_id))
		{
			$participants = $this->so->participants($users_or_course_id, true, true, $required_role);
			if (isset($group))
			{
				$participants = array_filter($participants, static function($participant) use ($group, $staff)
				{
					return $participant['participant_role'] == self::ROLE_STUDENT ?
						(int)$participant['participant_group'] === $group : $staff;
				});
			}
			$users_or_course_id = array_keys($participants);
		}


		return $this->onlineUsers($users_or_course_id);
	}

	/**
	 * Get online users, either from push-server or active sessions
	 * @param $users
	 * @return void
	 */
	protected function onlineUsers($users_to_check = [])
	{
		// for push via fallback (no native push) we use the heartbeat (constant polling of notification app)
		if(Api\Json\Push::onlyFallback())
		{
			return array_map(static function ($row)
			{
				return (int)$row['account_id'];
			}, Api\Session::session_list(0, 'DESC', 'session_dla', true, [
				'account_id' => $users_to_check,
			]));
		}
		// for native push we ask the push-server who is active
		return array_intersect($users_to_check, (array)Api\Json\Push::online());
	}

	/**
	 * Push given data to everyone online
	 *
	 * Do NOT send private data, use pushOnline pushing to only online participants of a course!
	 *
	 * @param int $course_id
	 * @param int|string $id push-id eg. "$course_id:$video_id:$comment_id"
	 * @param string $type "add", "update", ...
	 * @param array $data
	 * @param bool $on_shutdown =true false: send direct, true: send after response to client
	 * @throws Api\Json\Exception
	 */
	protected function pushAll($id, string $type, array $data)
	{
		if (!$this->push_enabled)
		{
			return;
		}
		$push = new Api\Json\Push(Api\Json\Push::ALL);
		$push->apply("egw.push", [[
			'app'   => self::APPNAME,
			'id'    => $id,
			'type'  => $type,
			'acl'   => $data,
			'account_id' => $GLOBALS['egw_info']['user']['account_id'],
		]]);
	}

	/**
	 * Delete a comment
	 *
	 * @param $comment_id
	 * @return int affected rows
	 * @throws Api\Exception\NoPermission
	 * @throws Api\Exception\NotFound
	 * @throws Api\Exception\WrongParameter
	 */
	public function deleteComment($comment_id)
	{
		if (!($comment = $this->so->readComment($comment_id)) ||
			!($course = $this->so->read(['course_id' => $comment['course_id']])))
		{
			throw new Api\Exception\NotFound();
		}
		// only course-admins and owner of comment is allowed to (mark as) delete a comment
		if (!($this->isAdmin($course) || $comment['account_id'] == $this->user))
		{
			throw new Api\Exception\NoPermission();
		}
		// notify everyone about deleted comment
		if (($ret = $this->so->deleteComment($comment_id)))
		{
			$this->pushAll($comment['course_id'].':'.$comment['video_id'].':'.$comment['comment_id'],
				'delete', []);
		}
		return $ret;
	}

	protected static $role2label = [
		self::ROLE_ADMIN => 'admin',
		self::ROLE_TEACHER => 'teacher',
		self::ROLE_TUTOR => 'tutor',
		self::ROLE_STUDENT => 'student',
	];

	/**
	 * Return role-label for a participant
	 *
	 * @param array $participant with values for key "account_id" and "pariticipant_role"
	 * @param array|null $course
	 * @return string
	 */
	public static function role2label(array $participant, ?array $course=null)
	{
		if ($course && $participant['account_id'] == $course['course_owner'])
		{
			return 'admin';
		}
		return self::$role2label[$participant['participant_role']] ?? throw new \InvalidArgumentException("Invalid participant_role value $participant[participant_role]");
	}

	public static function label2role(?string $role=null)
	{
		if (empty($role))
		{
			return self::ROLE_STUDENT;
		}
		if (($value = array_search($role, self::$role2label, true)) === false)
		{
			throw new \InvalidArgumentException("Invalid participant role '$role'!");
		}
		return $value;
	}

	/**
	 * Current user is an admin or (co-)owner of a given course
	 *
	 * @param int|array $course =null default check for creating new courses
	 * @return bool
	 */
	public function isAdmin($course)
	{
		// EGroupware Admins are always allowed (checked for $this->user, NOT the ambient session,
		// as this instance might have been constructed for a different $_account_id, eg. Bo::file_access())
		if (self::isSuperAdmin($this->user)) return true;

		// if no course given --> deny
		if (empty($course))
		{
			return false;
		}

		// if a course given check it exists
		if ((!is_array($course) || empty($course['course_owner'])) &&
			!($course = $this->so->read(['course_id' => is_array($course) ? $course['course_id'] : $course])))
		{
			return false;
		}
		// owner himself or personal edit-rights from owner (deputy rights)
		if (!!($this->grants[$course['course_owner']] & ACL::EDIT))
		{
			return true;
		}
		// user has co-owner role on course
		return $this->isParticipant($course, self::ROLE_ADMIN);
	}

	/**
	 * Check if current user is at least a teacher of the given course (or admin)
	 *
	 * @param int|array $course course_id or course-array with course_id, course_owner and optional participants
	 * @return boolean true if teacher or admin, false otherwise
	 * @throws Api\Exception\WrongParameter
	 */
	public function isTeacher($course)
	{
		return $this->isParticipant($course, self::ROLE_TEACHER);
	}

	/**
	 * Check if current user is at lease a tutor of a course (or teacher or admin)
	 *
	 * @param int|array $course course_id or course-array with course_id, course_owner and optional participants
	 * @return boolean true if teacher or admin, false otherwise
	 * @throws Api\Exception\WrongParameter
	 */
	public function isTutor($course)
	{
		return $this->isParticipant($course, self::ROLE_TUTOR);
	}

	/**
	 * Check if current user is a participant of a course (or has at least required_rights)
	 *
	 * @param int|array $course course_id or course-array with course_id, course_owner and optional participants
	 * @param int $required_acl =0 self::ROLE_* or self::ACL_*
	 * @param bool $check_agreed =false true: check and return false, if course has a disclaimer and user has NOT agreed to it
	 * @return boolean true if participant or admin, false otherwise
	 * @throws Api\Exception\WrongParameter
	 */
	public function isParticipant($course, int $required_acl=0, bool $check_agreed=false)
	{
		// if we have participant infos put $this->user ACL in cache
		if (is_array($course) && isset($course['participants']))
		{
			$user = $this->user;
			$participants = array_filter($course['participants'], static function($participant) use ($user)
			{
				return is_array($participant) && $participant['account_id'] == $user && !isset($participant['participant_unsubscribed']);
			});
			$this->course_acl[$course['course_id']] = $participants ? current($participants)['participant_role'] : null;
		}
		if ($check_agreed)
		{
			if (!is_array($course))
			{
				$course = $this->read(['course_id' => $course], false, false, false);
			}
			$has_disclaimer = !empty($course['course_disclaimer']);
		}
		if(!$course)
		{
			return false;
		}
		$course_id = is_array($course) ? $course['course_id'] : $course;

		// no cached ACL --> read it from DB
		if(!array_key_exists($course_id, $this->course_acl) || $check_agreed)
		{
			$participants = $this->so->participants($course_id, $this->user);
			$this->course_acl[$course_id] = $participants[$this->user]['participant_role'];
		}
		$is_participant = isset($this->course_acl[$course_id]) && ($this->course_acl[$course_id] & $required_acl) === $required_acl ||
			// course-owner is always regarded as subscribed, while others need to explicitly subscribe
			is_array($course) && $course['course_owner'] == $this->user ||
			// as isAdmin() calls isParticipant($course, self::ROLE_ADMIN) we must NOT check/call isAdmin() again!
			$required_acl && $required_acl !== self::ROLE_ADMIN && $this->isAdmin($course);

		if ($is_participant && $check_agreed && $has_disclaimer && empty($participants[$this->user]['participant_agreed']))
		{
			return false;
		}
		return $is_participant;
	}

	/**
	 * Check if current user belongs to the staff of a course
	 *
	 * @param int|array $course
	 * @param bool $role_name=true true: return name of role, false: return integer Bo::ROLE_*
	 * @return ?string|int "admin", "teacher", "tutor" or null for student, integer self::ROLE_*
	 * @throws Api\Exception\WrongParameter
	 */
	public function isStaff($course, bool $role_name=true)
	{
		return $this->isAdmin($course) ? ($role_name ? 'admin' : self::ROLE_ADMIN) :
			($this->isTeacher($course) ? ($role_name ? 'teacher' : self::ROLE_TEACHER) :
				($this->isTutor($course) ? ($role_name ? 'tutor' : self::ROLE_TUTOR) :
					($role_name ? null : self::ROLE_STUDENT)));
	}

	/**
	 * Set or remove admin rights / rights to create lectures
	 *
	 * @param int $account_id
	 * @param bool $allow true: make user and admin, false: remove admin rights
	 */
	public static function setAdmin($account_id, $allow = true)
	{
		if ($allow)
		{
			$GLOBALS['egw']->acl->add_repository(self::APPNAME, self::ACL_ADMIN_LOCATION, $account_id, 1);
		}
		else
		{
			$GLOBALS['egw']->acl->delete_repository(self::APPNAME, self::ACL_ADMIN_LOCATION, $account_id);
		}
	}

	/**
	 * Check if a given user is a teacher / can create courses
	 *
	 * @param ?int $account_id default current user
	 * @return bool
	 */
	public static function checkTeacher($account_id=null)
	{
		if (self::isSuperAdmin($account_id))
		{
			return true;
		}
		// NOT cached in a static: get_ids_for_location() is a cheap, uncached DB lookup, and a
		// static here would freeze the admin list as of whichever account happened to trigger the
		// very first call in the process - stale for every account granted/revoked afterwards
		$admins = $GLOBALS['egw']->acl->get_ids_for_location(self::ACL_ADMIN_LOCATION, 1, self::APPNAME);
		if (empty($account_id))
		{
			$account_id = $GLOBALS['egw_info']['user']['account_id'];
		}
		foreach($admins as $admin)
		{
			if ($admin > 0 ? $account_id == $admin : in_array($account_id, Api\Accounts::getInstance()->members($admin, true)))
			{
				return true;
			}
		}
		return false;
	}

	/**
	 * Current user can edit accounts or reset passwords aka is an EGroupware admin
	 *
	 * @param ?int $account_id
	 * @return bool
	 */
	public static function isSuperAdmin(?int $account_id=null)
	{
		if (empty($account_id))
		{
			return !empty($GLOBALS['egw_info']['user']['apps']['admin']);
		}
		// NOT cached in a static - see the identical comment in checkTeacher() above
		$admins = $GLOBALS['egw']->acl->get_ids_for_location('run', 1, 'admin');
		$memberships = Api\Accounts::getInstance()->memberships($account_id, true);
		$memberships[] = $account_id;
		return (bool)array_intersect($memberships, $admins);
	}

	/**
	 * Prefix of password hash
	 */
	const PASSWORD_HASH_PREFIX = '$2y$';

	/**
	 * Check course access code, if one is set
	 *
	 * @param int $course_id
	 * @param string|true $password Course access code to subscribe to password protected courses
	 *    true to not check the code (used when accessing a course via LTI)
	 * @param ?int& $group on return group to join, if configured
	 * @return bool
	 * @throws Api\Exception\WrongParameter invalid $course_id
	 * @throws Api\Exception\WrongUserinput wrong access code
	 */
	public function checkSubscribe($course_id, $password, ?int &$group=null)
	{
		// do not check for subscribed, nor for LTI (password === true) check ACL (as handled by LTI platform)
		if (!($course = $this->read($course_id, false, $password !== true)))
		{
			throw new Api\Exception\WrongParameter("Course #$course_id not found!");
		}
		if ($course['course_closed'])
		{
			throw new Api\Exception\WrongParameter("Course #$course_id is already closed!");
		}
		if ($password !== true && !empty($course['course_password']) &&
			!(password_verify($password, $course['course_password']) ||
				// check for passwords in cleartext, if configured
				substr($course['course_password'], 0, 4) !== self::PASSWORD_HASH_PREFIX &&
				$password === $course['course_password']))
		{
			throw new Api\Exception\WrongUserinput(lang('You entered a wrong course access code!'));
		}

		// should we assign a group, we need to check the existing students assignments
		if (!empty($course['course_groups']) && substr($course['groups_mode'], -4) === 'auto' &&
			($participants = $this->so->participants($course_id)))
		{
			$groups = [];
			// if we want N groups, make sure they all exist
			for($g=1; $g <= $course['course_groups']; ++$g)
			{
				$groups[$g] = 0;
			}
			// count participants per group
			foreach($participants as $participant)
			{
				if ($participant['participant_role'] == self::ROLE_STUDENT && !empty($participant['participant_group']))
				{
					$groups[$participant['participant_group']]++;
				}
			}
			// sort the smallest group first
			asort($groups, SORT_NUMERIC|SORT_ASC);
			// if we want N groups, pick the first one (with the least number of students)
			if ($course['course_groups'] > 0)
			{
				// sort
				$group = array_key_first($groups);
			}
			else
			{
				// if we want max N per group, check if all existing groups (the smallest first) are full
				foreach($groups as $group => $num)
				{
					if ($num < abs($course['course_groups']))
					{
						break;
					}
				}
				// if all existing groups are full, start a new one
				if ($num >= abs($course['course_groups']))
				{
					for($group=1; isset($groups[$group]) && $groups[$group] >= abs($course['course_groups']); ++$group)
					{

					}
				}
			}
		}
		return true;
	}

	/**
	 * Subscribe or unsubscribe from a course
	 *
	 * Only teachers can (un)subscribe others, and only as students - registering someone with a
	 * staff role (teacher, tutor or admin) requires being a course-admin or the course-owner.
	 *
	 * Self-subscribing (the client-facing REST/UI path, ie. $password not the trusted `true` used
	 * internally eg. by save() auto-subscribing a course-creator, or copyCourse()) is always as a
	 * plain student, no matter what role was requested - a real superadmin still ends up as admin
	 * via the existing isSuperAdmin() check below, consistent with the rest of this class.
	 *
	 * @param int|int[] $course_id one or multiple course_id's, subscribe only supported for a single course_id (!)
	 * @param boolean $subscribe =true true: subscribe, false: unsubscribe
	 * @param ?int $account_id =null default current user
	 * @param string|true $password password to subscribe to password protected courses
	 *    true to not check the password (used when accessing a course via LTI)
	 * @param int $role=0 role to set
	 * @param ?Api\DateTime $agreed=null time user agreed to disclaimer
	 * @throws Api\Exception\WrongParameter invalid $course_id
	 * @throws Api\Exception\WrongUserinput wrong password
	 * @throws Api\Exception\NoPermission
	 * @throws Api\Db\Exception
	 */
	public function subscribe($course_id, $subscribe = true, ?int $account_id = null, $password = null, int $role=0, ?Api\DateTime $agreed=null)
	{
		$self = !isset($account_id) || $account_id == $this->user;

		if (!$self)
		{
			foreach ((array)$course_id as $id)
			{
				if (!$this->isTeacher($id))
				{
					throw new Api\Exception\NoPermission("Only teachers are allowed to (un)subscribe others!");
				}
				// registering someone with a staff role requires being a course-admin or the owner
				if ($subscribe && $role > self::ROLE_STUDENT && $password !== true && !$this->isAdmin($id) &&
					($course = $this->so->read(['course_id' => $id])) && $course['course_owner'] != $this->user)
				{
					throw new Api\Exception\NoPermission("Only course-admins or the course-owner are allowed to register staff!");
				}
			}
		}
		elseif ($subscribe && $password !== true)
		{
			// the untrusted, client-facing self-subscribe path is always as a plain student
			$role = self::ROLE_STUDENT;
		}
		if ($subscribe && is_array($course_id))
		{
			throw new Api\Exception\WrongParameter("Can only subscribe to single courses!");
		}
		if ($subscribe)
		{
			$this->checkSubscribe($course_id, $password, $group);
		}
		if (Bo::isSuperAdmin($account_id))
		{
			$role = Bo::ROLE_ADMIN;
		}
		if (!$this->so->subscribe($course_id, $subscribe, $account_id ?: $this->user, $role, $group, $agreed))
		{
			throw new Api\Db\Exception(lang('Error (un)subscribing!'));
		}
		if ($subscribe)
		{
			$this->pushParticipants($course_id, 'add', [[
				'account_id' => $this->user,
				'participant_role'  => $role,
				'participant_group' => null,
			]]);
		}
		else
		{
			// Remove preferences
			$preferences = new Api\Preferences($account_id ?: $this->user);
			$preferences->read();
			foreach ((array)$course_id as $course_id)
			{
				$preferences->delete_preference(self::APPNAME, '/^course_' . $course_id . '_/');
				$this->pushAll($course_id.':P', 'unsubscribe', [[
					'account_id' => $account_id ?: $this->user,
				]]);
			}
		}
	}

	/**
	 * Change nickname of current user
	 *
	 * @param int $course_id
	 * @param string $nickname
	 * @return string nickname set
	 * @throws Api\Exception\NoPermission
	 * @throws Api\Exception\WrongUserinput for invalid nicknames
	 */
	public function changeNickname(int $course_id, string $nickname)
	{
		if (!$this->isParticipant($course_id))
		{
			throw new Api\Exception\NoPermission();
		}
		if (preg_match('/\[\d+\]$/', $nickname))
		{
			throw new Api\Exception\WrongUserinput(lang('Nickname is already been taken, choose an other one'));
		}
		$nickname_lc = strtolower(trim($nickname));
		$participants = $this->so->participants($course_id);
		foreach($participants as $participant)
		{
			if (strtolower(self::participantName($participant, true)) === $nickname_lc ||
				strtolower(self::participantName($participant, false)) === $nickname_lc)
			{
				throw new Api\Exception\WrongUserinput(lang('Nickname is already been taken, choose an other one'));
			}
			if ($this->user === (int)$participant['account_id'])
			{
				$user_participant = $participant;
			}
		}
		if (empty($user_participant))
		{
			throw new Api\Exception\NotFound();
		}
		$this->so->changeNickname($course_id, $nickname, $this->user);

		// push changed nick to everyone currently online
		$this->pushParticipants($course_id, 'edit', [[
			'participant_alias' => $nickname,
		]+$user_participant]);

		return $nickname;
	}

	public function setNotifyParticipant(int $course_id, int $account_id, bool $notify)
	{
		if(!$this->isParticipant($course_id))
		{
			throw new Api\Exception\NoPermission();
		}
		if($account_id != $this->user && !$this->isParticipant($course_id, self::ROLE_ADMIN))
		{
			throw new Api\Exception\NoPermission();
		}
		$this->so->setNotifyParticipant($course_id, $account_id, $notify);
	}

	/**
	 * Close given course(s)
	 *
	 * @param int|int[] $course_id one or more course_id
	 * @param bool $close=true false: reopen course
	 * @throws Api\Exception\NoPermission
	 * @throws Api\Db\Exception
	 */
	public function close($course_id, bool $close=true)
	{
		// need to check every single course, as rights depend on being the owner/admin of a course
		foreach ((array)$course_id as $id)
		{
			if (!$this->isAdmin($id))
			{
				throw new Api\Exception\NoPermission("Only admins are allowed to close courses!");
			}
		}
		if (!$this->so->close($course_id, $close))
		{
			throw new Api\Db\Exception(lang('Error closing course!'));
		}
		// push locked courses as delete (ignoring re-opened courses for now)
		foreach ((array)$course_id as $id)
		{
			$this->pushAll((int)$id, $close ? 'delete' : 'update', []);
		}
	}

	/**
	 * reads row matched by key and puts all cols in the data array
	 *
	 * @param array|int $keys array with keys or scalar course_id
	 * @param bool $check_subscribed=true false: do NOT check if current user is subscribed, but use ACL to check visibility of course
	 * @param bool $check_acl=true false: do NOT check if current user has read rights to the course
	 * @param bool $list_videos=true false: do NOT add videos
	 * @return array|boolean data if row could be retrieved else False
	 * @throws Api\Exception\NoPermission if not subscribed
	 * @throws Api\Exception\WrongParameter
	 */
	function read($keys, bool $check_subscribed = true, bool $check_acl = true, bool $list_videos=true)
	{
		if (!is_array($keys)) $keys = ['course_id' => $keys];

		// ACL filter (expanded by so->search to (course_owner OR course_org)
		if (!$check_subscribed && $check_acl)
		{
			$keys['acl'] = array_keys($this->grants);
		}

		if (($course = $this->so->read($keys)))
		{
			$course = $this->db2data($course);

			$course['participants'] = $this->so->participants($keys['course_id'], false, null);

			// ACL check (we check isAdmin($course) too, to not error out for super-admins)
			if ($check_subscribed && !$this->isParticipant($course) && !self::isSuperAdmin())
			{
				throw new Api\Exception\NoPermission();
			}
			if ($list_videos)
			{
				$course['videos'] = $this->listVideos(['course_id' => $course['course_id']]);
			}
			$clm = json_decode($this->so->readCLMeasurementsConfig($course['course_id']), true);
			$course['clm'] = is_array($clm) ? $clm : self::init()['clm'];

			$course['cats'] = $this->so->readCategories($course['course_id']);

			$course['config'] = $this->config['course:' . $course['course_id']];
		}
		return $course;
	}

	/**
	 * Read categories
	 *
	 * @param int $course_id
	 * @param bool $index_by_cat_id true: use cat_id as index, false: use index 0, 1, ...
	 * @return array returns array of categories
	 */
	public function readCategories(int $course_id, bool $index_by_cat_id=false)
	{
		return $this->so->readCategories($course_id, $index_by_cat_id);
	}

	/**
	 * Transform DB to internal data
	 *
	 * @param array $course
	 * @return array
	 */
	protected function db2data(array $course)
	{
		if (!empty($course['course_groups']))
		{
			$course['groups_mode'] = $course['course_groups'] < 0 ? 'size' : 'number';
			if (abs($course['course_groups']) >= 64) $course['groups_mode'] .= '-auto';
			$course['course_groups'] = abs($course['course_groups']) & 63;
		}
		if(!empty($course['export_columns']) && is_string($course['export_columns']))
		{
			$course['export_columns'] = explode(',', $course['export_columns']);
		}

		$course['allow_neutral_lf_categories'] = $course['allow_neutral_lf_categories'] ? true : false;
		return $course;
	}

	/**
	 * Transform internal data to DB
	 *
	 * @param array $course
	 * @return array
	 */
	protected function data2db(array $course)
	{
		if (!empty($course['groups_mode']))
		{
			list($mode, $auto) = explode('-', $course['groups_mode']);
			$course['course_groups'] = ($mode === 'size' ? -1 : 1) * ($course['course_groups'] + ($auto === 'auto' ? 64 : 0));
		}
		$course['allow_neutral_lf_categories'] = intval($course['allow_neutral_lf_categories']);
		return $course;
	}

	/**
	 * Get display-name of a participant
	 *
	 * @param array $participant values for keys account_id (required), and optional participant_role and participant_alias
	 * @param bool $is_staff true: formatting is for staff (always full name) or student (only full name for staff members)
	 * @return string
	 * @throws Api\Exception\NotFound
	 * @throws Api\Exception\WrongParameter
	 */
	public static function participantName(array $participant, bool $is_staff)
	{
		if ($is_staff || $participant['participant_role'] != self::ROLE_STUDENT)
		{
			$account = Api\Accounts::getInstance()->read($participant['account_id']);
			return $account['account_firstname'].' '.$account['account_lastname'];
		}
		if (!empty($participant['participant_alias']))
		{
			return $participant['participant_alias'];
		}
		return (Api\Accounts::id2name($participant['account_id'], 'account_firstname') ?: '').' ['.$participant['account_id'].']';
	}

	/**
	 * Get clientside participant object
	 *
	 * @param array $participant values for keys account_id, participant_role and participant_alias
	 * @param bool $is_staff formatting for staff or students
	 * @return array values for keys value, label, role and group (plus title for staff with nickname)
	 * @throws Api\Exception\NotFound
	 * @throws Api\Exception\WrongParameter
	 */
	public static function participantClientside(array $participant, bool $is_staff)
	{
		return [
			'value' => (int)$participant['account_id'],
			'label' => self::participantName($participant, $is_staff),
			'role' => (int)$participant['participant_role'],
			'group' => (int)$participant['participant_group'] ?: null,
			'active' => !isset($participant['participant_unsubscribed']),
		]+($is_staff ? [
			'title' => self::participantName($participant, false),
		] : []);
	}

	/**
	 * saves the content of data to the db
	 *
	 * @param array $keys =null if given $keys are copied to data before saving => allows a save as
	 * @param string|array $extra_where =null extra where clause, eg. to check an etag, returns true if no affected rows!
	 * @return array saved data
	 * @throws Api\Db\Exception on error
	 * @throws Api\Exception\WrongParameter
	 */
	function save($keys = null, $extra_where = null)
	{

		if (empty($keys['course_id']) ? !self::checkTeacher() : !$this->isTeacher($keys['course_id']))
		{
			throw new Api\Exception\NoPermission("You have no permission to update course with ID '$keys[course_id]'!");
		}
		// hash password if not "cleartext" storage is configured and user changed it
		if (!empty($keys['course_password']) && $this->config['coursepassword'] !== 'cleartext' &&
			substr($keys['course_password'], 0, 4) !== self::PASSWORD_HASH_PREFIX)
		{
			$keys['course_password'] = password_hash($keys['course_password'], PASSWORD_BCRYPT);
		}
		if (!empty($keys['course_id']) &&
			($modified = $this->so->participantsModified($keys['course_id'], $keys['participants'] ?? [], $keys['course_owner'] ?? null)) &&
			!$this->isTeacher($keys['course_id']))
		{
			throw new Api\Exception\NoPermission("Only teachers are allowed to modify participants!");
		}
		$keys = $this->data2db($keys);
		// only update modified participants
		if (($err = $this->so->save((isset($modified) ? ['participants' => $modified] : []) + $keys)))
		{
			throw new Api\Db\Exception(lang('Error saving course!'));
		}
		$course = $this->db2data($this->so->data);

		// subscribe teacher/course-admin to course (true to not check/require password)
		if (empty($keys['course_id'])) $this->subscribe($course['course_id'], true, null, true, Bo::ROLE_ADMIN);

		$course['participants'] = $keys['participants'] ?: [];
		$course['videos'] = $keys['videos'] ?: [];

		foreach ($course['videos'] as $key => &$video)
		{
			if (!$video || !is_int($key)) continue;    // leave UI added empty lines or other stuff alone

			if (!empty($keys['clm']) && $keys['clm']['tests_duration_check'])
			{
				$video['video_test_duration'] = empty($keys['clm']['tests_duration_times']) ? 10080 : $keys['clm']['tests_duration_times'];
			}
			$video['course_id'] = $course['course_id'];
			$video['video_id'] = $this->saveVideo($video);
		}
		if (!empty($keys['clm']))
		{

			// add ids base on array index, client side doesn't send the id part as it's a readonly textbox
			if (!empty($keys['clm']['process']['questions']))
			{
				foreach ($keys['clm']['process']['questions'] as $index => &$q)
				{
					if ($index == 0) continue;
					if (empty($q['id'])) $q['id'] = $index;
				}
			}
			// add ids base on array index, client side doesn't send the id part as it's a readonly textbox
			if (!empty($keys['clm']['post']['questions']))
			{
				foreach ($keys['clm']['post']['questions'] as $index => &$q)
				{
					if ($index == 0) continue;
					if (empty($q['id'])) $q['id'] = $index;
				}
			}

			$this->so->updateCLMeasurementsConfig($course['course_id'], $keys['clm']);
		}

		if (!empty($keys['cats']))
		{
			$cat_ids = [];
			foreach($keys['cats'] as $key => &$cat)
			{
				$cat['course_id'] = $course['course_id'];
				$cat += (array)json_decode($cat['data'], true);
				$original_cat_id = $cat['cat_id'];
				$cat['parent_id'] = !empty($cat['parent_id']) && isset($cat_ids[$cat['parent_id']]) ? $cat_ids[$cat['parent_id']] : null;
				$cat['cat_id'] = $this->so->updateCategory($cat);
				if($original_cat_id)
				{
					$cat_ids[$original_cat_id] = $cat['cat_id'];
				}
				else
				{
					// Adding a new cat, don't delete it in deleteCategories
					$cat_ids[] = $cat['cat_id'];
				}
				// encode the newly generated value back into data
				$cat['data'] = json_encode($cat);
			}
			$this->so->deleteCategories($course['course_id'], $cat_ids, true);
			array_unshift($keys['cats'], false);
			$course['cats'] = $keys['cats'];
		}

		// Save course config
		$config = array_intersect_key($keys['config'] ?? [], array_flip(static::COURSE_CONFIG_SETTINGS));
		Api\Config::save_value('course:' . $course['course_id'], $config ?? null, self::APPNAME, true);

		// Save course preferences
		$preferences = new Api\Preferences($this->user);
		$preferences->read();
		$preferences->delete_preference(self::APPNAME, '/^course_' . $course['course_id'] . '_/', 'default');
		foreach($keys['course_preferences'] as $pref => $value)
		{
			$preferences->add(self::APPNAME, 'course_' . $course['course_id'] . '_' . $pref, $value, 'default');
		}
		$preferences->save_repository(true, 'default');

		// push course updates to participants (new course are ignored for now)
		if (!empty($keys['course_id']))
		{
			$this->pushCourse($keys['course_id'], 'update');
		}
		// push modified participants eg. changed roles or groups
		if (!empty($keys['course_id']) && $modified)
		{
			$this->pushParticipants($course['course_id'], 'update', $modified);
		}
		return $course;
	}

	/**
	 * Save a single video
	 *
	 * @param array $video
	 * @return int
	 * @throws Api\Db\Exception
	 * @throws Api\Exception\WrongParameter
	 */
	function saveVideo(array $video)
	{
		if (is_array($video['video_limit_access']))
		{
			$video['video_limit_access'] = $video['video_limit_access'] ? implode(',', $video['video_limit_access']) : null;
		}
		if(is_array($video['video_test_options']))
		{
			$test_options = $video['video_test_options'];
			$video['video_test_options'] = 0;
			foreach($test_options as $mask)
			{
				$video['video_test_options'] |= $mask;
			}
		}
		// add extra checkbox, if set, again to bitmap-array
		if(!empty($video['video_readonly_after_test']))
		{
			$video['video_test_options'] |= Bo::TEST_OPTION_VIDEO_READONLY_AFTER_TEST;
		}
		unset($video['video_readonly_after_test']);
		if(!empty($video['video_teacher_comments_are_free']))
		{
			$video['video_test_options'] |= Bo::TEST_OPTION_TEACHER_FREE_COMMENT;
		}
		unset($video['video_teacher_comments_are_free']);
		if(!empty($video['video_hide_teacher_comment_text']))
		{
			$video['video_test_options'] |= Bo::TEST_OPTION_HIDE_TEACHER_COMMENT_TEXT;
		}
		unset($video['video_hide_teacher_comment_text']);
		if(!empty($video['new_url']))
		{
			$upload = $video['new_url'];
			// Remove existing
			if($video['video_hash'])
			{
				unlink($this->videoPath($video));
				if (class_exists(VideoS3::class))
				{
					// switching to an external URL: no local file left to sync, so the old S3
					// object (if any) is now permanently orphaned - clean it up
					VideoS3::deleteObjects($video['video_hash']);
				}
			}

			unset($video['new_url'], $video['video_hash']);
			self::checkVideoURL($upload, $content_type);
			$video = array_merge($video, [
				'video_type' => explode('/', $content_type)[1],
				'video_url'  => $upload,
			]);
			unset($video['new_url'], $video['video_hash']);
			$video['video_src'] = $this->videoSrc($video);
		}
		if(!empty($video['video_upload']))
		{
			if(!(preg_match(self::VIDEO_MIME_TYPES, $mime_type = $video['video_upload']['type']) ||
				preg_match(self::VIDEO_MIME_TYPES, $mime_type = Api\MimeMagic::filename2mime($video['video_upload']['name']))))
			{
				throw new Api\Exception\WrongUserinput(lang('Invalid type of video, please use mp4 or webm!'));
			}
			// Remove existing
			$old_video_hash = $video['video_hash'] ?? null;
			if($video['video_hash'])
			{
				unlink($this->videoPath($video));
			}
			$video = array_merge($video, [
				'video_type' => explode('/', $mime_type)[1],    // "video/"
				'video_hash' => $video['video_hash'] ?? Api\Auth::randomstring(64),
			]);
			if(!copy($video['video_upload']['tmp_name'], $this->videoPath($video, true)))
			{
				throw new Api\Exception\WrongUserinput(lang("Failed to store uploaded video!"));
			}
			unset($video['video_url'], $video['video_upload']);
			$video_uploaded = true;
		}
		$video['video_id'] = $this->so->updateVideo($video);
		if (class_exists(VideoS3::class) && !empty($video_uploaded))
		{
			// video_hash is usually REUSED here, not regenerated - reset the sync state so the new
			// file content gets (re-)uploaded under the same key, regardless of whether it changed
			VideoS3::resetSyncState((int)$video['video_id']);
			VideoS3::installJobs();
			if (!empty($old_video_hash) && $old_video_hash !== $video['video_hash'])
			{
				// the hash changed (rare - eg. an external-URL-only video getting a real upload for
				// the first time): that old S3 object, if any, is now permanently orphaned
				VideoS3::deleteObjects($old_video_hash);
			}
		}
		if(!empty($video['livefeedback']) && !empty($video['livefeedback']['session_interval']))
		{
			$this->so->saveLivefeedback($video['livefeedback']);
		}
		// Remove start & end dates if not set, other places expect them to have a value if present
		foreach(['video_published_start', 'video_published_end'] as $pub_date)
		{
			if(isset($video[$pub_date]) && !$video[$pub_date])
			{
				unset($video[$pub_date]);
			}
		}
		return $video['video_id'];
	}

	/**
	 * Initialize a new course
	 *
	 * @return array
	 */
	function init()
	{
		return $this->data = [
			'course_owner' => $this->user,
			'course_org' => $GLOBALS['egw_info']['user']['account_primary_group'],
			'participants' => [],
			'videos' => [],
			'course_options' => 0,
			'clm' => ['process' => ['questions' => [[]]], 'post' => ['questions' => [[]]]],
			'cats' => Bo::initCategories()
		];
	}

	/**
	 * Generates predefined categories for newly created course
	 * @return array
	 */
	static function initCategories()
	{
		$cats = [];
		$predefined = ["white", "green", "red", "yellow"];
		$index = 0;
		foreach($predefined as $key => $item)
		{
			$parentIndex = $index+1;
			$cats[] = [
				"cat_id" => "new_".$parentIndex,
				"cat_name"=> $item,
				"cat_description" => "",
				"course_id"=>0,
				"parent_id" => null,
				"cat_color" => $item,
			];
			$index++;
			foreach (["like", "dislike"] as $sub)
			{
				++$index;
				$cats[] = [
					"cat_id" => "new_".$index,
					"cat_name"=> $sub,
					"cat_description" => "",
					"course_id"=>0,
					"parent_id" => "new_".$parentIndex,
					"cat_color" => $sub == "like" ? "#00ff00" : "#ff0000",
					"type" => "lf",
					"value"=> $sub == "like" ? "p" : "n",
				];
			}
		}
		return $cats;
	}

	/**
	 * Get name of course identified by $entry
	 *
	 * Is called as hook to participate in the linking
	 *
	 * @param int|array $entry int course_id or array with course data
	 * @return string/boolean string with title, null if course not found, false if no perms to view it
	 */
	function link_title($entry)
	{
		if (!is_array($entry))
		{
			// need to preserve the $this->data
			$backup =& $this->data;
			unset($this->data);
			$entry = $this->read(['course_id' => $entry], false, true, false);
			// restore the data again
			$this->data =& $backup;
		}
		if (!$entry)
		{
			return $entry;
		}
		return $entry['course_name'];
	}

	/**
	 * Query smallPART for courses matching $pattern
	 *
	 * Is called as hook to participate in the linking
	 *
	 * @param string $pattern pattern to search
	 * @param array $options Array of options for the search
	 * @return array with course_id - title pairs of the matching entries
	 */
	function link_query($pattern, array &$options = array())
	{
		$limit = false;
		$need_count = false;
		if ($options['start'] || $options['num_rows'])
		{
			$limit = array($options['start'], $options['num_rows']);
			$need_count = true;
		}
		$result = [];
		foreach ($this->search($pattern, false, '', '', '%', false, 'OR', $limit, null, '', $need_count) as $row)
		{
			$result[$row['course_id']] = $this->link_title($row);
		}
		$options['total'] = $need_count ? $this->so->total : count($result);
		return $result;
	}

	/**
	 * Record student watched (part of) a video
	 *
	 * @param array $data [
	 *	course_id : int
	 *	video_id  : int
	 *	position  : int|float start-position in video in sec
	 *	starttime : string|DateTime start-time
	 *	duration  : int|float duration = end- - start-position
	 *	endtime   : string|DateTime end-time
	 *	paused    : int number of times paused
	 * ]
	 * @param ?int $account_id default current user
	 * @param ?int $watch_id to update existing record
	 * @return int watch_id to update the record
	 * @throws Api\Exception\WrongParameter
	 * @throws Api\Exception\NoPermission
	 */
	public function recordWatched(array $data, $account_id = null, $watch_id = null)
	{
		// check ACL, same gate as recordCLMeasurement() - we can't check test running, as this
		// particular post request can run after a test has stopped
		if (!$this->isParticipant($data['course_id']) || !$this->videoAccessible($data['video_id'], $is_admin, false))
		{
			throw new Api\Exception\NoPermission();
		}
		return $this->so->recordWatched($data, $account_id ?: $this->user, $watch_id);
	}

	/**
	 * Get data of last time a video was watched eg. it's watch_position
	 *
	 * @param int $course_id
	 * @param int $video_id
	 * @param ?int $account_id
	 * @return array|false
	 * @throws Api\Exception\NoPermission
	 */
	public function lastWatched($course_id, $video_id, $account_id=null)
	{
		// check ACL, same gate as recordCLMeasurement()/recordWatched()
		if (!$this->isParticipant($course_id) || !$this->videoAccessible($video_id, $is_admin, false))
		{
			throw new Api\Exception\NoPermission();
		}
		return $this->so->lastWatched($course_id, $video_id, $account_id);
	}

	/**
	 * Record a Cognitive Load Measurement
	 *
	 * @param int $course_id
	 * @param int $video_id
	 * @param string $cl_type measurement type
	 * @param array $data measurement data JSON encoded
	 * @param int|null $account_id default current user
	 * @param int|null $cl_id id to update existing records
	 * @return false|int
	 * @throws Api\Exception\WrongParameter|Api\Exception\NoPermission
	 */
	public function recordCLMeasurement(int $course_id, int $video_id, string $cl_type, array $data, ?int $account_id=null, ?int $cl_id=null)
	{
		// check ACL, "readonly" videos are not allowed for update
		// we can't check test running because this particular post request can run after stop.
		if (!$this->isParticipant($course_id) || !$this->videoAccessible($video_id, $admin, false))
		{
			throw new Api\Exception\NoPermission();
		}
		return $this->so->recordCLMeasurement($course_id, $video_id, $cl_type, $data, $account_id, $cl_id);
	}

	/**
	 * Move newly uploaded files into its relative comment dir
	 *
	 * @param $course_id
	 * @param $video_id
	 * @param $comment_id
	 *
	 * @todo user file access needs to be considered here before any file operation is permitted
	 */
	public function save_comment_attachments($course_id, $video_id, $comment_id, $file_list)
	{
		// don't do any file operations if there's no course, video or comment info provided
		if (empty($course_id) || empty($video_id) || empty($comment_id)) return;

		$path = "/apps/smallpart/$course_id/$video_id/{$GLOBALS['egw_info']['user']['account_lid']}/comments/";

		$files = Api\Vfs::find("{$path}.new/",	array('type' => 'f', 'maxdepth' => 1));

		foreach($files as &$file)
		{
			$file_name = is_array($file) && $file['name'] ? $file['name'] : Api\Vfs::basename($file);
			if(!$file_name || !in_array($file_name, $file_list))
			{
				continue;
			}
			$file_path = is_array($file) ? ($file['tmp_name'] ?? $file['path']) : $file;
			if (!is_dir($target_dir=$path.$comment_id))
			{
				Api\Vfs::mkdir($target_dir, 0755, true);
			}
			Api\Vfs::rename($file_path, $target_dir.'/'.$file_name);
		}
		// remove the temp new directory
		Api\Vfs::rmdir("{$path}.new/");
	}

	/**
	 * Check access to files and directories
	 *
	 * We currently support a $video_id subdirectory under the course-directory (/apps/smallpart/$course_id) to which
	 * students have only access, if the video is accessible, eg. not draft.
	 *
	 * In video-directory with support the following sub-directories
	 * - "all": staff write, students read
	 *  - $account_lid: owner: write, staff: write, other students: read, if not comments from other students are hidden
	 *
	 * Plus one directory that is NOT under a video: "all" directly under the course-directory is the
	 * course-wide equivalent - staff write, participants read - holding the course's default task
	 * ("all/task/") and anything else staff share with the whole course.
	 *
	 * @param int $course_id
	 * @param int $check Acl::READ for read and Acl::EDIT for write or delete access
	 * @param string $rel_path path relative to course-director directory
	 * @param ?int $user =null for which user to check, default current user
	 * @return bool|int true if access is granted or false otherwise AND result independent of $rel_path, int=0|1 if result depends on rel_path
	 * we only return:
	 * - false: if not a participant and therefore NO access is not depending on $rep_path
	 * - true: if staff with full access, therefore not depending on $rel_path
	 * - otherwise we return 0 or 1, to not cache the result, as it depends on $rel_path
	 */
	public static function file_access($course_id, int $check, $rel_path, ?int $user=null)
	{
		if (!is_numeric($course_id) || $course_id <= 0)
		{
			return false;   // no a valid course-id
		}
		// instantiate for given user or current
		$bo = new self($user);

		// course directory: participants read, staff write
		if (empty($rel_path))
		{
			return $bo->isParticipant($course_id, $check == Acl::EDIT ? self::ROLE_TUTOR : self::ROLE_STUDENT) ? 1 : false;
		}

		// staff has all rights (also to student dirs!)
		if ($bo->isTutor($course_id))
		{
			return true;
		}

		list($video_id, $account_lid) = explode('/', $rel_path);

		// "all" directly under the course-directory is the course-wide counterpart of a material's own
		// "all": staff write, participants read. It holds the course's default task, which every
		// material without a task of its own borrows, and anything else staff want to hand the whole
		// course. Without this it fails the numeric $video_id check below and no student sees any of it.
		if ($video_id === 'all')
		{
			return (int)($check == Acl::READ && $bo->isParticipant($course_id, self::ROLE_STUDENT));
		}

		// check video is accessible eg. not draft for students
		if (!is_numeric($video_id) || $video_id <= 0 ||
			!($video = $bo->readVideo($video_id)) || !$bo->videoAccessible($video))
		{
			return 0;
		}

		// students have read-rights to "all"
		if ($account_lid === 'all')
		{
			return (int)($check == Acl::READ);
		}

		// owner has all rights to his directory
		if ($account_lid === Api\Accounts::id2name($bo->user))
		{
			return 1;
		}

		// other students read rights, if not comments of other students are hidden
		return (int)($check == Acl::READ && $video['video_options'] != self::COMMENTS_HIDE_OTHER_STUDENTS);
	}

	/**
	 * Read CLM records
	 *
	 * @param int $course_id must match video_id
	 * @param int $video_id
	 * @param string $cl_type
	 * @param int|null $account_id
	 * @param string $extra_where
	 * @return array|null
	 * @throw Exception\NoPermission| WrongParameter
	 */
	public function readCLMeasurementRecords(int $course_id, int $video_id, string $cl_type, ?int $account_id=null, string $extra_where= '')
	{
		// check required parameters
		if (empty($course_id) || empty($video_id) || empty($cl_type))
		{
			throw new Api\Exception\WrongParameter("Missing course_id or video_id or cl_type values!");
		}
		// check ACL, allowing "readonly" videos & not started tests
		if(!$this->isParticipant($course_id) ||
			$this->videoAccessible($video_id, $is_admin,true,$err, false, $video) === false ||
			$course_id != $video['course_id'])
		{
			throw new Api\Exception\NoPermission();
		}
		$records =  $this->so->readCLMeasurementRecords($course_id, $video_id, $cl_type,
			$is_admin || $this->isTeacher($course_id) ? $account_id : null, $extra_where);

		return is_array($records) ? $records : null;
	}

	/**
	 * Read livefeedback records
	 *
	 * @param int $course_id
	 * @param int $video_id
	 * @return array|Api\ADORecordSet|null
	 * @throws Api\Exception\WrongParameter
	 */
	public function readLivefeedback(int $course_id, int $video_id)
	{
		// check required parameters
		if (empty($course_id) || empty($video_id))
		{
			throw new Api\Exception\WrongParameter("Missing course_id or video_id values!");
		}
		$records = $this->so->readLivefeedback($course_id, $video_id);
		return is_array($records) ? $records : null;
	}

	public function updateLivefeedback($data)
	{
		$this->so->saveLivefeedback($data);
	}

	/**
	 * Copy a course, along with its participants and videos
	 *
	 * @param int $course_id Course to copy from
	 * @param int[]|null $videos Video IDs to keep, null for all
	 * @param array|null $categories Categories to keep, null for all
	 * @param array|null $participants Participants to keep, null for all
	 * @param array $options Map of options:
	 *   - comments: bool - Whether to copy comments (default: false)
	 *   - questions: bool - Whether to copy questions (default: false)
	 * @return array The newly created course data
	 * @throws WrongParameter
	 */
	public function copyCourse($course_id, $videos = null, $categories = null, $participants = null, $options = [])
	{
		// Courses::action()'s own 'copy_course'/'copy_no_participants' entries are marked
		// 'x-teacher' => true (teacher-only in the UI) - enforce that here too, not just hide the button
		if (!$this->isTeacher($course_id))
		{
			throw new Api\Exception\NoPermission\Record();
		}
		$course = $this->read(['course_id' => $course_id]);
		if(!is_array($course))
		{
			throw new Api\Exception\WrongParameter("Could not load course '{$course_id}'");
		}
		$this->so->data = [];
		$subscribe = true;
		unset($course['course_id']);

		// Copy videos
		$videos = $videos === null ? $course['videos'] : array_intersect_key($course['videos'], array_flip($videos));
		$course['videos'] = [];
		$original_video_ids = [];
		foreach($videos as $video)
		{
			$original_video_ids[] = $video['video_id'];
			unset($video['course_id'], $video['video_id']);
			$course['videos'][] = $video;
		}

		// Copy categories
		$categories = $categories === null ? $course['cats'] : (array)$categories;
		$course['cats'] = [];

		// If not copying participants but we are copying comments, copy participants but set them as unsubscribed
		if($options['comments'] && is_array($participants) && count($participants) == 0)
		{
			$subscribe = false;
			$participants = $course['participants'];
		}
		// Copy participants, unless participants are provided
		$participants = $participants === null ? $course['participants'] : (array)$participants;
		$course['participants'] = [];

		$course = $this->save($course);

		// Save categories now that we have the course ID
		$cat_ids = [];
		// If no categories, use the predefined categories
		if(count($categories) == 0)
		{
			$categories = Bo::initCategories();
		}
		foreach($categories as &$cat)
		{
			$cat['course_id'] = $course['course_id'];
			$cat += (array)json_decode($cat['data'], true);
			$original_cat_id = $cat['cat_id'];
			unset($cat['cat_id']);
			$cat['parent_id'] = !empty($cat['parent_id']) && isset($cat_ids[$cat['parent_id']]) ? $cat_ids[$cat['parent_id']] : null;
			$cat['cat_id'] = $this->so->updateCategory($cat);
			if($original_cat_id)
			{
				$cat_ids[$original_cat_id] = $cat['cat_id'];
			}
			// encode the newly generated value back into data
			$cat['data'] = json_encode($cat);
		}

		// Copy video materials & comments
		$new_video_ids = array_map(function ($video)
		{
			return $video['video_id'];
		}, $course['videos']);
		$this->copyVideoData($original_video_ids, $new_video_ids, $options, $cat_ids);

		// Copy questions
		if($options['questions'])
		{
			$this->copyQuestions($original_video_ids, $new_video_ids, $course);
		}
		// Now we can subscribe participants
		foreach($participants as $participant)
		{
			$this->subscribe($course['course_id'], true, $participant['account_id'], true, $participant['participant_role']);
			if(!$subscribe && $participant['account_id'] !== $course['course_owner'])
			{
				// Need to be subscribed before unsubscribe
				$this->subscribe($course['course_id'], false, $participant['account_id'], true, $participant['participant_role']);
			}
		}
		$this->setLastVideo(['course_id' => $course['course_id']]);
		return $this->read($course);
	}


	/**
	 * Copy video content and related data from one video to another
	 *
	 * Copies:
	 * - Video file itself (if it exists)
	 * - Comments
	 * - All VFS files/attachments
	 *
	 * @param array $old_video_ids Source video IDs to copy from
	 * @param array $new_video_ids Target video IDs to copy to
	 * @param array $options Map of options:
	 *   - comments: bool - Whether to copy comments (default: false)
	 * @throws Api\Exception\WrongParameter|Api\Exception\NotFound
	 */

	private function copyVideoData(array $old_video_ids, array $new_video_ids, $options, $cat_id_map)
	{
		$id_map = array_combine($old_video_ids, $new_video_ids);
		foreach($id_map as $old_video_id => $new_video_id)
		{
			$old_video = $this->readVideo($old_video_id);
			$new_video = $this->readVideo($new_video_id);
			$old_course_id = $old_video['course_id'];
			$new_course_id = $new_video['course_id'];

			// Prerequisites
			if($old_video['video_published_prerequisite'])
			{
				if(!is_array($old_video['video_published_prerequisite']))
				{
					$old_video['video_published_prerequisite'] = explode(',', $old_video['video_published_prerequisite']);
				}
				$new_video['video_published_prerequisite'] = array_map(function ($prereq) use ($id_map)
				{
					return $id_map[$prereq] ?? $prereq;
				}, $old_video['video_published_prerequisite']);
				$this->saveVideo($new_video);
			}

			// Copy video file if it exists
			if(!empty($old_video['video_hash']) && empty($old_video['video_url']))
			{
				try
				{
					$source = $this->videoPath($old_video);
					$target = $this->videoPath($new_video, true);
					if(!copy($source, $target))
					{
						error_log("Failed to copy video file from $source to $target");
					}
				}
				catch (\Throwable $e)
				{
					error_log("Error copying video file: " . $e->getMessage());
				}
			}

			// Comments
			$comment_id_map = [];
			if($options['comments'])
			{
				$comments = $this->so->listComments(['video_id' => $old_video_id]);
				foreach($comments as &$comment)
				{
					$old_comment_id = $comment['comment_id'];
					unset($comment['comment_id']);
					$comment['course_id'] = $new_course_id;
					$comment['video_id'] = $new_video_id;
					$cats = explode(':', $comment['comment_cat']);
					$comment['comment_cat'] = implode(':', array_map(function ($cat_id) use ($cat_id_map)
					{
						return $cat_id_map[$cat_id] ?? $cat_id;
					}, $cats));
					$comment_id_map[$old_comment_id] = $this->so->saveComment($comment);
				}
			}

			// VFS Files
			$old_vfs_path = "/apps/smallpart/{$old_course_id}/{$old_video_id}/";
			if(Vfs::is_dir($old_vfs_path))
			{
				$new_vfs_path = "/apps/smallpart/{$new_course_id}/{$new_video_id}/";
				Vfs::mkdir($new_vfs_path);
				Vfs::copy_files([$old_vfs_path], $new_vfs_path);

				// Comment attachments are filed by user / comment ID
				$vfs_options = [
					'path_preg' => '/.+\/comments\//'
				];
				$wrap = function ($id)
				{
					return "/comments/{$id}";
				};
				$old_ids = array_map($wrap, array_keys($comment_id_map));
				$new_ids = array_map($wrap, $comment_id_map);
				foreach(Vfs::find($new_vfs_path, $vfs_options) as $dir)
				{
					Vfs::rename($dir, str_replace($old_ids, $new_ids, $dir));
				}
			}
		}
	}

	/**
	 * Copy the questions
	 *
	 * @param array $old_video_ids
	 * @param array $new_video_ids
	 * @param $course
	 * @return void
	 * @throws Api\Exception\NoPermission
	 * @throws WrongParameter
	 */
	private function copyQuestions(array $old_video_ids, array $new_video_ids, &$course)
	{
		$id_map = array_combine($old_video_ids, $new_video_ids);
		foreach($id_map as $old_video_id => $new_video_id)
		{
			$questions = Overlay::read(['video_id' => $old_video_id]);
			foreach($questions['elements'] as &$question)
			{
				unset($question['overlay_id']);
				$question['course_id'] = $course['course_id'];
				if($question['video_id'])
				{
					$question['video_id'] = $id_map[$question['video_id']];
				}
				Overlay::write($question);
			}
		}
	}

	/**
	 * Get a count of comments made on each video since the last time the material was accessed
	 *
	 * Takes into account material comment settings
	 *
	 * @param $course_id
	 * @param array|null $video_id
	 * @return array
	 * @throws Api\Exception\NoPermission
	 * @throws WrongParameter
	 */
	public function materialNewCommentCount($course_id, ?array $video_id)
	{
		$account_filter = [];
		try
		{
			$course = $this->read(['course_id' => $course_id]);
		}
		catch (\Throwable $e)
		{
			// Don't care about errors, just give empty results
			return [];
		}
		if($this->isTutor($course))
		{
			// no comment filter for course-admin / teacher
		}
		elseif($this->isParticipant($course))
		{
			$deny = null;
			if(empty($video_id))
			{
				$video_id = $course['videos'];
			}
			foreach($video_id as $index => $video)
			{
				$allowed = [];
				if(!is_array($video))
				{
					$video = $this->readVideo($video);
				}
				$where = [So::COMMENTS_TABLE . '.video_id' => $video['video_id']];
				if(in_array($video['video_options'], [self::COMMENTS_DISABLED]))
				{
					unset($video_id[$index]);
					continue;
				}
				if(in_array($video['video_options'], [self::COMMENTS_GROUP, self::COMMENTS_GROUP_HIDE_TEACHERS]))
				{
					$participants = $this->so->participants($course['course_id'], true);
					$staff = array_keys(array_filter($participants, static function ($participant)
					{
						return $participant['participant_role'] != self::ROLE_STUDENT;
					}));
					$group = $participants[$this->user]['participant_group'];
					$groupmembers = array_keys(array_filter($participants, static function ($participant) use ($group)
					{
						return $participant['participant_group'] == $group && $participant['participant_role'] == self::ROLE_STUDENT;
					}));
				}
				else
				{
					$staff = array_keys($this->so->participants($course['course_id'], true, true, self::ROLE_TUTOR));
					$groupmembers = [];
				}
				$option_filter = $this->videoOptionsFilter(
					$video['video_options'],
					$staff, $allowed, $deny, $groupmembers
				);
				foreach($option_filter as $key => $filter)
				{
					$where[(is_string($key) ? So::COMMENTS_TABLE . '.' : '') . $key] = $filter;
				}
				$account_filter[] = Api\Db\SqlFragment::raw('(' . $GLOBALS['egw']->db->column_data_implode(' AND ', $where) . ')');
			}
		}
		return $this->so->materialNewCommentCount($course_id, $video_id, $account_filter);
	}

	/**
	 * Check if the user is allowed to upload a video to the course
	 *
	 * @param $course_id
	 * @param $account_id
	 * @return boolean
	 */
	public function canUpload($course)
	{
		if(!is_array($course) || !is_array($course['videos']))
		{
			$course = $this->read(['course_id' => $course]);
		}

		// Teachers can upload
		if($this->isTeacher($course))
		{
			return true;
		}

		// Students can't upload if course is not configured or not participating
		if(!$course['student_uploads'] || !$this->isParticipant($course, 0, true))
		{
			return false;
		}

		$count = 0;
		foreach($course['videos'] as $id => $video)
		{
			if($video['owner'] == $GLOBALS['egw_info']['user']['account_id'])
			{
				$count++;
			}
		}
		return $count < (int)$course['student_uploads'];
	}
}