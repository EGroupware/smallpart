<?php
/**
 * EGroupware SmallParT: only admins configure LTI platforms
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
use EGroupware\SmallParT\LTI;

/**
 * LTI platforms are site configuration (smallpart's config rows, keyed by issuer): LTI\Config::index() saves a
 * submitted platform for an admin only. A non-admin is refused and nothing is stored.
 *
 * The non-admin is a fresh account in a test group only (not in Default), with the smallpart run right.
 * The platform's issuer is on a reserved, non-existing domain. smallpart's config rows are put back to the
 * snapshot taken before each test.
 */
class LtiPlatformConfigTest extends LoggedInTest
{
	use AclFixtureTrait;

	const APP = 'smallpart';

	/** @var string[] config_name => config_value of smallpart before the test */
	protected $snapshot;

	/** @var string issuer of the submitted platform */
	protected $iss;

	protected function setUp() : void
	{
		parent::setUp();
		$this->snapshot = $this->configRows();
		$this->iss = 'https://acltest-'.bin2hex(random_bytes(3)).'.example.invalid';
	}

	protected function tearDown() : void
	{
		try
		{
			$db = $GLOBALS['egw']->db;
			$rows = $this->configRows();
			foreach(array_diff_key($rows, $this->snapshot) as $name => $value)
			{
				$db->delete('egw_config', ['config_app' => self::APP, 'config_name' => $name], __LINE__, __FILE__);
			}
			foreach(array_diff_assoc($this->snapshot, $rows) as $name => $value)
			{
				$db->insert('egw_config', ['config_value' => $value], ['config_app' => self::APP, 'config_name' => $name],
					__LINE__, __FILE__);
			}
			Api\Config::init_static(true);
			$this->assertSame($this->snapshot, $this->configRows(), 'smallpart config restored');
		}
		finally
		{
			$this->restoreAclFixtures();
			parent::tearDown();
		}
	}

	protected function configRows() : array
	{
		$rows = [];
		foreach($GLOBALS['egw']->db->select('egw_config', 'config_name,config_value', ['config_app' => self::APP],
			__LINE__, __FILE__) as $row)
		{
			$rows[$row['config_name']] = $row['config_value'];
		}
		ksort($rows);
		return $rows;
	}

	/**
	 * Names of the config rows of the submitted platform
	 */
	protected function platformRows() : array
	{
		// the config name is the issuer cut to 28 characters and the LTI version
		$prefix = substr($this->iss, 0, 28).':';
		return array_values(array_filter(array_keys($this->configRows()), fn($name) => strpos($name, $prefix) === 0));
	}

	/**
	 * Submit one new LTI 1.3 platform with button apply, as the logged-in user
	 *
	 * The platforms already configured are submitted unchanged, as the form does: missing ones are removed.
	 *
	 * @return bool false if refused with NoPermission
	 */
	protected function submitPlatform() : bool
	{
		$iss = $this->iss;
		$content = [false];
		foreach(Api\Config::read(self::APP) as $name => $platform)
		{
			if (substr($name, 0, 4) !== 'http') continue;
			$platform['deployment'] = implode("\n", (array)$platform['deployment']);
			$content[] = $platform;
		}
		$content['button'] = ['apply' => true];
		$content[] = ['iss' => $iss, 'lti_version' => '1.3', 'client_id' => 'acltest-client', 'deployment' => 'acltest-deployment',
			'auth_token_url' => "$iss/token", 'auth_login_url' => "$iss/login", 'key_set_url' => "$iss/jwks",
			'account_name' => 'email'];
		// render the form into a json response, as when the page is loaded into the framework, not as a full page
		$framework = $GLOBALS['egw']->framework;
		$framework->response = Api\Json\Response::get();
		$framework->response->initResponseArray();
		ob_start();
		try
		{
			(new LTI\Config())->index($content);
			return true;
		}
		catch (Api\Exception\NoPermission $e)
		{
			return false;
		}
		finally
		{
			ob_end_clean();
			$framework->response = null;
		}
	}

	public function testNonAdminCanNotAddPlatform()
	{
		$actor = $this->createTestAccount();
		$this->isolateTestAccount($actor, [$this->createTestGroup([$actor])], [self::APP]);

		$submitted = $this->asTestAccount($actor, function()
		{
			$this->assertArrayNotHasKey('admin', $GLOBALS['egw_info']['user']['apps'], 'the actor is no admin');
			return $this->submitPlatform();
		});
		$this->assertFalse($submitted, 'refused');
		$this->assertSame([], $this->platformRows(), 'no platform stored');
	}

	public function testAdminAddsPlatform()
	{
		$this->asAdmin(fn() => $this->submitPlatform());
		$this->assertCount(1, $this->platformRows(), 'the platform is stored');
	}
}
