<?php
/**
 * EGroupware SmallParT: questions, comments and notes stay within the course the user has rights in
 *
 * @link https://www.egroupware.org
 * @package smallpart
 * @license https://spdx.org/licenses/AGPL-3.0-or-later.html GNU Affero General Public License v3.0 or later
 */

namespace EGroupware\SmallParT\Access;

require_once __DIR__.'/../../../api/tests/LoggedInTest.php';
require_once __DIR__.'/../../../api/tests/AclFixtureTrait.php';

use EGroupware\Api;
use EGroupware\Api\AclFixtureTrait;
use EGroupware\Api\LoggedInTest;
use EGroupware\Api\Vfs;
use EGroupware\SmallParT\Bo;
use EGroupware\SmallParT\Overlay;
use EGroupware\SmallParT\Student;

/**
 * The actor is a stranger to course B, a student of course C and the admin (teacher) of its own course A:
 * - the questions of B (with their correct answers) are not returned, neither by question id nor for B in a list
 *   of courses;
 * - as teacher of A the actor can not move or rewrite B's question, nor add a question to B's video, while it
 *   adds and updates questions of A's video;
 * - the comments of C's video hide the other students' comments, also when the video is not given;
 * - the note directory, created as root, is only made for a video of the given course, and the course must be a
 *   plain id (no path).
 *
 * Owner, actor and bystander are fresh accounts in test groups only (not in Default), with the smallpart run right.
 * B belongs to the group of owner and bystander, A and C to the actor's group (so the actor may open C).
 * Courses, videos, participants, B's multiple-choice question and the bystander's comment on C's video are
 * inserted directly. Course rows and the course directories in the VFS are removed in tearDown().
 */
class CourseBoundaryTest extends LoggedInTest
{
	use AclFixtureTrait;

	const APP = 'smallpart';

	/** @var int[] course name => course_id */
	protected $courses = [];

	/** @var int[] video name => video_id */
	protected $videos = [];

	/** @var int question of course B */
	protected $question;

	/** @var int */
	protected $owner;

	/** @var int */
	protected $actor;

	/** @var int */
	protected $bystander;

	/** @var string unique tag of this test's fixtures */
	protected $tag;

	protected function setUp() : void
	{
		parent::setUp();
		$this->tag = 'acltest_'.bin2hex(random_bytes(3));
		$this->owner = $this->createTestAccount();
		$this->actor = $this->createTestAccount();
		$this->bystander = $this->createTestAccount();
		$actor_group = $this->createTestGroup([$this->actor]);
		$owner_group = $this->createTestGroup([$this->owner, $this->bystander]);
		$this->isolateTestAccount($this->owner, [$owner_group], [self::APP]);
		$this->isolateTestAccount($this->bystander, [$owner_group], [self::APP]);
		$this->isolateTestAccount($this->actor, [$actor_group], [self::APP]);

		$db = $GLOBALS['egw']->db;
		$B = $this->course('B', $this->owner, $owner_group, [$this->owner => Bo::ROLE_ADMIN, $this->bystander => Bo::ROLE_STUDENT]);
		$VB = $this->video('B', $B, Bo::COMMENTS_SHOW_ALL);
		$db->insert('egw_smallpart_overlay', ['course_id' => $B, 'video_id' => $VB,
			'overlay_type' => 'smallpart-question-multiplechoice', 'overlay_start' => 1, 'overlay_question_mode' => 0,
			'overlay_duration' => 5, 'overlay_data' => json_encode(['question' => "{$this->tag} question", 'answers' => [
				['answer' => "{$this->tag} correct", 'id' => 'a1', 'correct' => true, 'score' => '1'],
				['answer' => "{$this->tag} wrong", 'id' => 'a2', 'correct' => false, 'score' => '0']]])],
			false, __LINE__, __FILE__, self::APP);
		$this->question = (int)$db->get_last_insert_id('egw_smallpart_overlay', 'overlay_id');

		$C = $this->course('C', $this->owner, $actor_group,
			[$this->owner => Bo::ROLE_ADMIN, $this->actor => Bo::ROLE_STUDENT, $this->bystander => Bo::ROLE_STUDENT]);
		$VC = $this->video('C', $C, Bo::COMMENTS_HIDE_OTHER_STUDENTS);
		$db->insert('egw_smallpart_comments', ['course_id' => $C, 'account_id' => $this->bystander, 'video_id' => $VC,
			'comment_starttime' => 1, 'comment_color' => 'ffffff', 'comment_deleted' => 0,
			'comment_added' => json_encode(["{$this->tag} hidden comment"]), 'comment_created' => new Api\DateTime('now')],
			false, __LINE__, __FILE__, self::APP);

		$A = $this->course('A', $this->actor, $actor_group, [$this->actor => Bo::ROLE_ADMIN]);
		$this->video('A', $A, Bo::COMMENTS_SHOW_ALL);
	}

	protected function tearDown() : void
	{
		$courses = array_values($this->courses);
		$this->courses = [];
		try
		{
			$db = $GLOBALS['egw']->db;
			if ($courses)
			{
				foreach(['egw_smallpart_comments', 'egw_smallpart_overlay', 'egw_smallpart_answers', 'egw_smallpart_participants',
					'egw_smallpart_lastvideo', 'egw_smallpart_videos', 'egw_smallpart_courses'] as $table)
				{
					$db->delete($table, ['course_id' => $courses], __LINE__, __FILE__, self::APP);
				}
				$db->delete('egw_history_log', ['history_appname' => self::APP, 'history_record_id' => $courses], __LINE__, __FILE__);
			}
			if ($this->question)
			{
				$db->delete('egw_smallpart_overlay', ['overlay_id' => $this->question], __LINE__, __FILE__, self::APP);
			}
			$this->asRoot(function() use ($courses)
			{
				foreach($courses as $id)
				{
					if (Vfs::file_exists("/apps/smallpart/$id")) Vfs::remove("/apps/smallpart/$id");
				}
				if ($this->owner && Vfs::file_exists($dir = $this->traversalTarget())) Vfs::remove($dir);
			});
		}
		finally
		{
			$this->restoreAclFixtures();
			parent::tearDown();
		}
	}

	protected function course(string $name, int $owner, int $org, array $participants) : int
	{
		$db = $GLOBALS['egw']->db;
		$db->insert('egw_smallpart_courses', ['course_name' => "{$this->tag} $name", 'course_owner' => $owner,
			'course_org' => $org, 'course_closed' => 0, 'course_options' => 0], false, __LINE__, __FILE__, self::APP);
		$course_id = $this->courses[$name] = (int)$db->get_last_insert_id('egw_smallpart_courses', 'course_id');
		foreach($participants as $account_id => $role)
		{
			$db->insert('egw_smallpart_participants', ['course_id' => $course_id, 'account_id' => $account_id,
				'participant_role' => $role, 'participant_subscribed' => new Api\DateTime('now')], false, __LINE__, __FILE__, self::APP);
		}
		return $course_id;
	}

	protected function video(string $name, int $course_id, int $options) : int
	{
		$db = $GLOBALS['egw']->db;
		$db->insert('egw_smallpart_videos', ['course_id' => $course_id, 'video_name' => "{$this->tag} $name",
			'video_type' => 'mp4', 'video_url' => 'https://example.org/acltest.mp4', 'video_published' => 1,
			'video_options' => $options, 'video_test_options' => 0, 'video_test_display' => 0,
			'video_livefeedback_simulated' => 0, 'video_s3_flags' => 0, 'video_date' => new Api\DateTime('now')],
			false, __LINE__, __FILE__, self::APP);
		return $this->videos[$name] = (int)$db->get_last_insert_id('egw_smallpart_videos', 'video_id');
	}

	/**
	 * Call an ajax method as the logged-in user and return its json response
	 *
	 * The Bo singleton holds the user it was created for, so it is created anew.
	 * NoPermission counts as refused: an empty response.
	 */
	protected function call(callable $method) : string
	{
		(new \ReflectionProperty(Bo::class, 'instance'))->setValue(null, null);
		$response = Api\Json\Response::get();
		$response->initResponseArray();
		ob_start();
		try
		{
			$method();
		}
		catch (Api\Exception\NoPermission $e)
		{
			return '';
		}
		finally
		{
			ob_end_clean();
		}
		return json_encode($response->returnResult());
	}

	protected function asActor(callable $callback)
	{
		return $this->asTestAccount($this->actor, $callback);
	}

	protected function asRoot(callable $callback)
	{
		$is_root = Vfs::$is_root;
		Vfs::$is_root = true;
		try
		{
			Vfs::clearstatcache();
			return $callback();
		}
		finally
		{
			Vfs::$is_root = $is_root;
		}
	}

	protected function exists(string $path) : bool
	{
		return $this->asRoot(fn() => Vfs::file_exists($path));
	}

	protected function overlayRow(int $overlay_id)
	{
		return $GLOBALS['egw']->db->select('egw_smallpart_overlay', 'course_id,video_id,overlay_data',
			['overlay_id' => $overlay_id], __LINE__, __FILE__, false, '', self::APP)->fetch();
	}

	protected function traversalTarget() : string
	{
		return '/home/'.Api\Accounts::id2name($this->owner)."/{$this->tag}_note";
	}

	public function testQuestionOfOtherCourseIsNotReadableById()
	{
		$out = $this->asActor(fn() => $this->call(fn() => Overlay::ajax_read(['overlay_id' => $this->question])));
		$this->assertStringNotContainsString("{$this->tag} question", $out, 'the question of a course the actor is no participant of');
		$this->assertStringNotContainsString("{$this->tag} correct", $out, 'nor its correct answer');
	}

	public function testQuestionsOfOtherCourseAreNotReadableInCourseList()
	{
		$out = $this->asActor(fn() => $this->call(fn() => Overlay::ajax_read(['course_id' => [$this->courses['B']]])));
		$this->assertStringNotContainsString("{$this->tag} question", $out);
	}

	public function testTeacherCanNotMoveOrRewriteQuestionOfOtherCourse()
	{
		$before = $this->overlayRow($this->question);
		// rights are checked for the actor's course A, the question belongs to B
		$this->asActor(fn() => $this->call(fn() => Overlay::ajax_write(['course_id' => $this->courses['A'],
			'video_id' => $this->videos['A'], 'overlay_id' => $this->question, 'overlay_type' => 'smallpart-question-text',
			'overlay_start' => 2, 'overlay_question_mode' => 0, 'question' => "{$this->tag} hijacked"])));
		$this->assertEquals($before, $this->overlayRow($this->question), 'the question of course B is unchanged');
	}

	public function testTeacherCanNotAddQuestionToVideoOfOtherCourse()
	{
		$this->asActor(fn() => $this->call(fn() => Overlay::ajax_write(['course_id' => $this->courses['A'],
			'video_id' => $this->videos['B'], 'overlay_type' => 'smallpart-question-text', 'overlay_start' => 4,
			'overlay_question_mode' => 0, 'question' => "{$this->tag} other video"])));
		$questions = [];
		foreach($GLOBALS['egw']->db->select('egw_smallpart_overlay', 'overlay_id', ['video_id' => $this->videos['B']],
			__LINE__, __FILE__, false, '', self::APP) as $row)
		{
			$questions[] = (int)$row['overlay_id'];
		}
		$this->assertSame([$this->question], $questions, 'no question added to the video of course B');
	}

	public function testTeacherWritesQuestionsOfOwnCourse()
	{
		['A' => $A] = $this->courses;
		$VA = $this->videos['A'];
		$read = $this->asActor(function() use ($A, $VA)
		{
			$this->call(fn() => Overlay::ajax_write(['course_id' => $A, 'video_id' => $VA,
				'overlay_type' => 'smallpart-question-text', 'overlay_start' => 3, 'overlay_question_mode' => 0,
				'question' => "{$this->tag} own"]));
			$id = (int)$GLOBALS['egw']->db->select('egw_smallpart_overlay', 'overlay_id', ['video_id' => $VA],
				__LINE__, __FILE__, false, '', self::APP)->fetchColumn();
			$this->assertNotEmpty($id, 'the teacher adds a question to the own video');
			$this->call(fn() => Overlay::ajax_write(['course_id' => $A, 'video_id' => $VA, 'overlay_id' => $id,
				'overlay_type' => 'smallpart-question-text', 'overlay_start' => 3, 'overlay_question_mode' => 0,
				'question' => "{$this->tag} own updated"]));
			return $this->call(fn() => Overlay::ajax_read(['video_id' => $VA, 'course_id' => $A]));
		});
		$this->assertStringContainsString("{$this->tag} own updated", $read, 'the updated question is read back');
	}

	public function testCommentsWithoutVideoHideOtherStudents()
	{
		$C = $this->courses['C'];
		$out = $this->asActor(fn() => [
			'with video' => $this->call(fn() => Student\Ui::ajax_listComments(['video_id' => $this->videos['C'], 'course_id' => $C])),
			'without video' => $this->call(fn() => Student\Ui::ajax_listComments(['course_id' => $C])),
		]);
		$this->assertStringNotContainsString("{$this->tag} hidden comment", $out['with video'], 'the video hides other students\' comments');
		$this->assertStringNotContainsString("{$this->tag} hidden comment", $out['without video'], 'also when no video is given');
	}

	public function testNoteIsNotCreatedForOtherCourse()
	{
		['B' => $B, 'C' => $C] = $this->courses;
		$VC = $this->videos['C'];
		$this->asActor(fn() => $this->call(fn() => Student\Ui::ajax_createNote((string)$B, $VC)));
		$this->assertFalse($this->exists("/apps/smallpart/$B/$VC"), 'no directory of C\'s video in course B');
	}

	public function testNoteIsCreatedForVideoOfOwnCourse()
	{
		$C = $this->courses['C'];
		$VC = $this->videos['C'];
		$this->asActor(fn() => $this->call(fn() => Student\Ui::ajax_createNote((string)$C, $VC)));
		$this->assertTrue($this->exists("/apps/smallpart/$C/$VC"), 'the note directory of the video');
	}

	public function testNoteCourseCanNotBeAPath()
	{
		$C = $this->courses['C'];
		$target = $this->traversalTarget();
		$this->asActor(fn() => $this->call(fn() => Student\Ui::ajax_createNote("$C/../../..$target", $this->videos['C'])));
		$this->assertFalse($this->exists($target), 'no directory in the owner\'s home');
		$this->assertFalse($this->exists("/apps/smallpart/$C/{$this->videos['C']}"), 'nor in the course');
	}
}
