<?php
/**
 * COmanage Registry Plugin Menu Items Test
 *
 * Portions licensed to the University Corporation for Advanced Internet
 * Development, Inc. ("UCAID") under one or more contributor license agreements.
 * See the NOTICE file distributed with this work for additional information
 * regarding copyright ownership.
 *
 * UCAID licenses this file to you under the Apache License, Version 2.0
 * (the "License"); you may not use this file except in compliance with the
 * License. You may obtain a copy of the License at:
 *
 * http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 *
 * @link          https://www.internet2.edu/comanage COmanage Project
 * @package       registry
 * @since         COmanage Registry v5.3.0
 * @license       Apache License, Version 2.0 (http://www.apache.org/licenses/LICENSE-2.0)
 */

declare(strict_types = 1);

namespace App\Test\TestCase\Controller;

use App\Lib\Enum\SuspendableStatusEnum;
use Cake\Core\App;
use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Menu items contributed by active plugins, rendered by Registry's menus.
 *
 * This runs against a set up Registry database (bin/cake database and
 * bin/cake setup with admin username test.admin), with the MenuHookFixture
 * plugin from tests/test_app/plugins present in local/plugins so the plugin
 * registry knows it. The fixture starts each test inactive.
 */
class PluginMenuItemsTest extends TestCase
{
  use IntegrationTestTrait;

  protected const ADMIN = 'test.admin';
  protected const MEMBER = 'menuhook.member';
  protected const FIXTURE = 'MenuHookFixture';

  // The links core renders without any plugin contribution
  protected const CORE_PLATFORM = ['/cos', '/plugins', '/traffic-detours'];
  protected const CORE_MAIN_COUNT = 5;

  protected int $coId;

  /**
   * Create an ordinary (non administrator) member of the COmanage CO, once.
   */

  public static function setUpBeforeClass(): void
  {
    parent::setUpBeforeClass();

    $Cos = TableRegistry::getTableLocator()->get('Cos');
    $coId = $Cos->find('COmanageCO')->firstOrFail()->id;
    $People = $Cos->People;

    $exists = $People->Identifiers->find()
                                  ->where(['identifier' => self::MEMBER])
                                  ->count();

    if ($exists > 0) {
      return;
    }

    $People->Names->setCurCoId($coId);
    $People->Identifiers->setCurCoId($coId);

    $opts = ['validate' => false, 'skipNormalization' => true];

    $person = $People->newEntity(['co_id' => $coId, 'status' => SuspendableStatusEnum::Active], $opts);
    $person->names = [$People->Names->newEntity([
      'type_id'      => $Cos->Types->getTypeId(coId: $coId, attribute: 'Names.type', value: 'official'),
      'given'        => 'Menu',
      'family'       => 'Member',
      'primary_name' => true
    ], $opts)];
    $person->identifiers = [$People->Identifiers->newEntity([
      'type_id'    => $Cos->Types->getTypeId(coId: $coId, attribute: 'Identifiers.type', value: 'network'),
      'identifier' => self::MEMBER,
      'login'      => true,
      'status'     => SuspendableStatusEnum::Active
    ], $opts)];

    $People->saveOrFail($person);
  }

  public function setUp(): void
  {
    parent::setUp();

    $this->coId = TableRegistry::getTableLocator()->get('Cos')->find('COmanageCO')->firstOrFail()->id;

    $this->assertSame(
      1,
      $this->pluginsTable()->find()->where(['plugin' => self::FIXTURE])->count(),
      'The MenuHookFixture plugin must be in local/plugins and registered (bin/cake database)'
    );

    $this->setFixture(SuspendableStatusEnum::Suspended);
    Configure::delete('MenuHookFixture.items');
  }

  public function tearDown(): void
  {
    $this->setFixture(SuspendableStatusEnum::Suspended);
    Configure::delete('MenuHookFixture.items');

    parent::tearDown();
  }

  public function testNoContributionRendersCoreMenusOnly(): void
  {
    $this->getAs(self::ADMIN, 'configuration');
    $this->assertResponseOk();

    $this->assertSame(self::CORE_PLATFORM, $this->hrefs('platform-menu'));
    $this->assertSame(self::CORE_PLATFORM, $this->hrefs('config-panel-platform-menu'));
    $this->assertSame($this->coreConfigurationHrefs(), $this->hrefs('configuration-menu'));
    $this->assertCount(self::CORE_MAIN_COUNT, $this->mainMenuLinks());

    // An ordinary member gets no main menu at all
    $this->getAs(self::MEMBER, 'dashboard');
    $this->assertResponseOk();
    $this->assertFalse($this->hasNavigationDrawer());
  }

  public function testAdministratorSeesItemInEachPlacement(): void
  {
    $this->contribute([
      'platform'      => [['label' => 'Fixture Platform', 'audience' => 'admin']],
      'configuration' => [['label' => 'Fixture Config', 'audience' => 'admin']],
      'main'          => [['label' => 'Fixture Main', 'audience' => 'admin']]
    ]);

    $this->getAs(self::ADMIN, 'configuration');
    $this->assertResponseOk();

    $item = '/menu-hook-fixture/fixture-items?co_id=' . $this->coId;

    $this->assertSame(['/cos', $item, '/plugins', '/traffic-detours'], $this->hrefs('platform-menu'));
    $this->assertSame(['/cos', $item, '/plugins', '/traffic-detours'], $this->hrefs('config-panel-platform-menu'));
    $this->assertContains($item, $this->hrefs('configuration-menu'));
    $this->assertCount(count($this->coreConfigurationHrefs()) + 1, $this->hrefs('configuration-menu'));

    $main = $this->mainMenuLinks();
    $this->assertCount(self::CORE_MAIN_COUNT + 1, $main);
    $this->assertSame($item, $main[self::CORE_MAIN_COUNT]['href']);
    $this->assertSame('Fixture Main', $main[self::CORE_MAIN_COUNT]['title']);

    $this->assertResponseContains('Fixture Platform');
    $this->assertResponseContains('Fixture Config');
  }

  public function testAdministratorOnlyItemIsHiddenFromMember(): void
  {
    $this->contribute([
      'platform'      => [['label' => 'Fixture Platform', 'audience' => 'admin']],
      'configuration' => [['label' => 'Fixture Config', 'audience' => 'admin']],
      'main'          => [['label' => 'Fixture Main', 'audience' => 'admin']]
    ]);

    $this->getAs(self::MEMBER, 'dashboard');
    $this->assertResponseOk();

    $this->assertFalse($this->hasNavigationDrawer());
    $this->assertResponseNotContains('Fixture Main');
    $this->assertResponseNotContains('menu-hook-fixture');
  }

  public function testMemberItemRendersMainMenuWithThatItemOnly(): void
  {
    $this->contribute([
      'main' => [
        ['label' => 'Fixture Member Item', 'audience' => 'member'],
        ['label' => 'Fixture Admin Item', 'audience' => 'admin']
      ]
    ]);

    $this->getAs(self::MEMBER, 'dashboard');
    $this->assertResponseOk();

    $this->assertTrue($this->hasNavigationDrawer());

    $main = $this->mainMenuLinks();
    $this->assertCount(1, $main);
    $this->assertSame('Fixture Member Item', $main[0]['title']);
    $this->assertSame('/menu-hook-fixture/fixture-items?co_id=' . $this->coId, $main[0]['href']);

    // No administrator affordances come with it
    $this->assertCount(0, $this->select('#all-button'));
    $this->assertResponseNotContains('Fixture Admin Item');
  }

  public function testInactivePluginContributesNothing(): void
  {
    $this->contribute([
      'platform'      => [['label' => 'Fixture Platform', 'audience' => 'member']],
      'configuration' => [['label' => 'Fixture Config', 'audience' => 'member']],
      'main'          => [['label' => 'Fixture Main', 'audience' => 'member']]
    ]);
    $this->setFixture(SuspendableStatusEnum::Suspended);

    $this->getAs(self::ADMIN, 'configuration');
    $this->assertResponseOk();

    $this->assertSame(self::CORE_PLATFORM, $this->hrefs('platform-menu'));
    $this->assertSame(self::CORE_PLATFORM, $this->hrefs('config-panel-platform-menu'));
    $this->assertSame($this->coreConfigurationHrefs(), $this->hrefs('configuration-menu'));
    $this->assertCount(self::CORE_MAIN_COUNT, $this->mainMenuLinks());

    $this->getAs(self::MEMBER, 'dashboard');
    $this->assertFalse($this->hasNavigationDrawer());
  }

  public function testContributedLinkRoutesToPluginController(): void
  {
    $this->contribute([
      'main' => [['label' => 'Fixture Main', 'audience' => 'member']]
    ]);

    $this->getAs(self::MEMBER, 'dashboard');
    $main = $this->mainMenuLinks();
    $this->assertCount(1, $main);
    $href = $main[0]['href'];

    [$path, $query] = explode('?', $href, 2);
    $params = Router::parseRequest(new ServerRequest(['url' => $path]));

    $this->assertSame('MenuHookFixture', $params['plugin']);
    $this->assertSame('FixtureItems', $params['controller']);
    $this->assertSame('index', $params['action']);
    $this->assertSame('co_id=' . $this->coId, $query);
    $this->assertSame(
      'MenuHookFixture\Controller\FixtureItemsController',
      App::className('MenuHookFixture.FixtureItems', 'Controller', 'Controller')
    );
  }

  /**
   * Make the fixture plugin active and have it offer the given items.
   *
   * @param array $items Item definitions keyed by placement
   */

  protected function contribute(array $items): void
  {
    Configure::write('MenuHookFixture.items', $items);
    $this->setFixture(SuspendableStatusEnum::Active);
  }

  protected function setFixture(string $status): void
  {
    $this->pluginsTable()->updateAll(['status' => $status], ['plugin' => self::FIXTURE]);
  }

  protected function pluginsTable(): \App\Model\Table\PluginsTable
  {
    return TableRegistry::getTableLocator()->get('Plugins');
  }

  /**
   * Request a Dashboards action for the current CO as the given user.
   *
   * @param string $user   Login identifier
   * @param string $action Dashboards action
   */

  protected function getAs(string $user, string $action): void
  {
    $this->session(['Auth' => ['external' => ['user' => $user]]]);
    $this->get('/dashboards/' . $action . '?co_id=' . $this->coId);
  }

  /**
   * Select elements of the response body by CSS selector, using an HTML5 parser.
   *
   * @param  string $selector CSS selector
   * @return array            Matching elements, in page order
   */

  protected function select(string $selector): array
  {
    $doc = \Dom\HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);

    return iterator_to_array($doc->querySelectorAll($selector));
  }

  /**
   * Link targets in the list with the given id, in page order.
   *
   * @param  string $id List element id
   * @return array      Link targets
   */

  protected function hrefs(string $id): array
  {
    $out = [];

    foreach ($this->select('ul#' . $id . ' a') as $a) {
      $out[] = $a->getAttribute('href');
    }

    return $out;
  }

  /**
   * Top level entries of the main menu.
   *
   * @return array Each entry's href and title
   */

  protected function mainMenuLinks(): array
  {
    $out = [];

    foreach ($this->select('ul#main-menu > li > a') as $a) {
      $out[] = ['href' => $a->getAttribute('href'), 'title' => $a->getAttribute('title')];
    }

    return $out;
  }

  protected function hasNavigationDrawer(): bool
  {
    return count($this->select('div#navigation-drawer')) === 1;
  }

  /**
   * The CO configuration links core renders on its own, in order.
   *
   * @return array Link targets
   */

  protected function coreConfigurationHrefs(): array
  {
    $paths = [
      'co-settings/manage', 'api-users', 'apis', 'authenticators', 'cous', 'clusters',
      'enrollment-flows', 'external-identity-sources', 'identifier-assignments',
      'message-templates', 'mostly-static-pages', 'normalizations', 'organization-sources',
      'pipelines', 'provisioning-targets', 'terms-and-conditions', 'themes', 'types'
    ];

    return array_map(fn($p) => '/' . $p . '?co_id=' . $this->coId, $paths);
  }
}
