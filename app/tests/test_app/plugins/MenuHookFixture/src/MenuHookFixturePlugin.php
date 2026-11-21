<?php
/**
 * COmanage Registry Menu Hook Test Fixture Plugin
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

namespace MenuHookFixture;

use App\Controller\Component\RegistryAuthComponent;
use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Routing\RouteBuilder;

/**
 * Test-only plugin that contributes menu items through the plugin menu hook.
 *
 * The items it contributes are read from Configure key MenuHookFixture.items,
 * so each test decides what the plugin offers. Each configured item names an
 * audience: "admin" (Platform or CO Administrators) or "member" (any member
 * of the current CO).
 */
class MenuHookFixturePlugin extends BasePlugin
{
  /**
   * Add routes for the plugin.
   *
   * @since  COmanage Registry v5.3.0
   * @param  RouteBuilder $routes Route builder
   */

  public function routes(RouteBuilder $routes): void
  {
    $routes->plugin(
      'MenuHookFixture',
      ['path' => '/menu-hook-fixture'],
      function (RouteBuilder $builder) {
        $builder->fallbacks();
      }
    );
  }

  /**
   * Contribute menu items to Registry's menus.
   *
   * @since  COmanage Registry v5.3.0
   * @param  RegistryAuthComponent $auth Authorization component for the current request
   * @param  int|null              $coId Current CO ID
   * @return array                       Menu items, keyed by placement
   */

  public function registryMenuItems(RegistryAuthComponent $auth, ?int $coId): array
  {
    $items = [];

    foreach (Configure::read('MenuHookFixture.items', []) as $placement => $defs) {
      foreach ($defs as $def) {
        $visible = ($def['audience'] === 'admin')
                   ? ($auth->isPlatformAdmin() || $auth->isCoAdmin($coId))
                   : $auth->isCoMember($coId);

        $items[$placement][] = [
          'label'      => $def['label'],
          'icon'       => 'extension',
          'controller' => 'fixture_items',
          'action'     => 'index',
          'visible'    => $visible
        ];
      }
    }

    return $items;
  }
}
