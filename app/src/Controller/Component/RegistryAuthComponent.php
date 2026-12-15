<?php
/**
 * COmanage Registry Auth Component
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
 * @since         COmanage Registry v5.0.0
 * @license       Apache License, Version 2.0 (http://www.apache.org/licenses/LICENSE-2.0)
 */

/**
 * As of Cake 4.0.0, Cake's native authnz stuff has been refactored into two plugins.
 * In theory this sounds great, but (1) the plugins are super complicated, (2) poorly
 * documented (configuration documentation is completely lacking, but also lack of
 * documentation on how to add a new Authenticator type), and (3) don't really seem to
 * support our use case well (see inability to detect restful, and a general lack
 * of support for externalizing authn to Apache).
 * On top of all that, it seems like this stuff gets rewritten in every major release,
 * creating unnecessary code churn in one of the hardest to debug parts of the code.
 * So let's do it ourselves with a targeted solution.
 *
 * The concept here is that RegistryAuthComponent takes control of the request
 * until authnz is complete. So if RegistryAuthComponent determines that the
 * request is not from a valid user, it is the component's responsibility to
 * generate the appropriate response (401 for REST, redirect to login for UI).
 *
 * After the initial authnz is completed, Controllers may make calls into the
 * Component to get specific information (eg: the authenticated username).
 */

declare(strict_types = 1);

namespace App\Controller\Component;

use \App\Lib\Enum\AuthenticationEventEnum;
use \App\Lib\Enum\SuspendableStatusEnum;
use \App\Lib\Enum\TemplateableStatusEnum;
use \Cake\Chronos\Chronos;
use \Cake\Controller\Component;
use \Cake\Core\Configure;
use \Cake\Datasource\Exception\RecordNotFoundException;
use \Cake\Datasource\Paging\PaginatedResultSet;
use \Cake\Event\EventInterface;
use \Cake\Http\Exception\ForbiddenException;
use \Cake\Http\Exception\UnauthorizedException;
use \Cake\ORM\ResultSet;
use \Cake\ORM\TableRegistry;
use \Cake\Utility\Inflector;

class RegistryAuthComponent extends Component
{
  use \App\Lib\Traits\LabeledLogTrait;
  
  // The successfully authenticated user
  protected ?string $authenticatedUser = null;
  
  // Was this an API user?
  protected bool $authenticatedApiUser = false;
  
  // Cached results
  protected array $cache = [];
  
  /**
   * Authenticate an API User.
   *
   * @since  COmanage Registry v5.0.0
   * @return bool True if authentication was successful, false otherwise.
   * @throws InvalidArgumentException
   */
  
  protected function authenticateApiUser(): bool {
    if(empty($_SERVER['PHP_AUTH_USER']) || empty($_SERVER['PHP_AUTH_PW'])) {
      $this->llog('error', "Empty value(s) received for PHP_AUTH_USER and/or PHP_AUTH_PW");
      throw new \InvalidArgumentException(__d('error', 'auth.api.invalid'));
    }
    
    $ApiUsers = TableRegistry::getTableLocator()->get('ApiUsers');
    
    try {
      // validateKey takes care of all validity logic, as well as rehashing (if needed)
      $this->cache['api_user']['co_id'] = $ApiUsers->validateKey($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'], $_SERVER['REMOTE_ADDR']);

      $this->authenticatedUser = $_SERVER['PHP_AUTH_USER'];
      $this->authenticatedApiUser = true;
      $this->llog('debug', "Authenticated API User \"" . $this->authenticatedUser . "\"");
        
      return true;
    }
    catch(\Exception $e) {
      $this->llog('debug', "User authentication failed: " . $e->getMessage());
      throw new \InvalidArgumentException($e->getMessage());
    }
    
    return false;
  }
  
  /**
   * Callback run prior to the request action.
   *
   * @since  COmanage Registry v5.0.0
   * @param  EventInterface $event Cake Event
   */
  
  public function beforeFilter(EventInterface $event) {
    $controller = $event->getSubject();
    $request = $controller->getRequest();
    $session = $request->getSession();
    
    $id = null;
    $passed = $request->getParam('pass');
    
    if(!empty($passed[0])) {
      $id = (int)$passed[0];
    }

    // Do we have an authenticated user session? We perform this check here
    // in case the Controller is handling auth but wants to call into RegistryAuthComponent
    // for authorization checks (like isCoOrCouAdmin).

    // Note we don't stuff anything into the session anymore, the only attribute
    // is the username, which is actually loaded by login.php.

    $auth = $session->read('Auth');

    if(empty($this->authenticatedUser) && !empty($auth['external']['user'])) {
      $this->authenticatedUser = $auth['external']['user'];
    }
    
    // Perform authorization check

    // Controllers can handle their own authn and/or authz, as indicated
    // by implementing the willHandleAuth() function. This applies to both
    // regular and API requests.

    $controllerAuthz = false;

    if(method_exists($controller, 'willHandleAuth')) {
      // The Controller might handle its own authn/z

      // We'll just let any exception bubble up
      $mode = $controller->willHandleAuth($event);

      switch($mode) {
        case 'authz':
          // The controller will handle authorization, but we still need
          // to make sure we have an authenticated user
          $controllerAuthz = true;
          break;
        case 'open':
          // The current request is open/public, no auth required
          $event->setResult(true);
          return;
          break;
        case 'no':
          // The controller will not do either authn or authz, so apply
          // standard behavior
          break;
        case 'yes':
          // The controller will handle both authn and authz, simply return
          // (The expectation is that the controller already performed the appropriate
          // checks before returning 'yes', on failure 'notauth' should be returned.)
          $event->setResult(true);
          return;
          break;
        case 'notauth':
          // The controller has rejected this request as unauthenticated or unauthorized
          throw new ForbiddenException(__d('error', 'perm'));
          break;
        default:
          throw new \InvalidArgumentException("Unknown willHandleAuth return value $mode");
          break;
      }
    }

    // Registry UI is now a hybrid implementation of VUE and CAKEPHP MVC.
    // In order to allow a logged-in user to reach out to the backend without
    // the need of an API User, but just with the use of the Session, we will
    // skip the API user authorization if a user Session is available.
    if(empty($auth) && $this->getConfig('apiUser')) {
      // There are no unauthenticated API calls, so always require a valid user
      
      try {
        if($this->authenticateApiUser()) {
          $authok = false;

          if($controllerAuthz) {
            // Don't merge these if statements together! We want to hand off
            // to the controller to determine if authz was met, and if not redirect
            // appropriately. We _don't_ want to call our own calculatePermission().
            if($controller->calculatePermission()) {
              // Controller asserts authorization successful
              $authok = true;
            }
          } elseif($this->calculatePermission(action: $request->getParam('action'), id: $id)) {
            // Authorization successful
            $authok = true;
          }

          if($authok) {
            // Record an Authentication Event, unless disabled for the current CO,
            // which should have been returned during authenticateApiUsre().

            $skipRecording = false;
            
            if(!empty($this->cache['api_user']['co_id'])) {
              $CoSettings = TableRegistry::getTableLocator()->get('CoSettings');

              $settings = $CoSettings->find()
                                     ->where(['co_id' => $this->cache['api_user']['co_id']])
                                     ->firstOrFail();

              $skipRecording = ($settings->authn_events_api_disable === true);
            }

            if(!$skipRecording) {
              $AuthenticationEvents = TableRegistry::getTableLocator()->get('AuthenticationEvents');
              
              $AuthenticationEvents->record(identifier: $this->authenticatedUser,
                                            eventType: AuthenticationEventEnum::ApiLogin,
                                            remoteIp: $_SERVER['REMOTE_ADDR']);
            }
            
            $event->setResult(true);
            return;
          }
        }
        
        // Permission denied
        throw new ForbiddenException(__d('error', 'perm'));
      }
      catch(RecordNotFoundException $e) {
        // The requested record does not exist. Because CO IDs are derived from existing
        // records (via primary links / CO resolution helpers), we cannot reliably
        // determine whether a privileged CO-scoped API user is actually related to
        // a record that failed with RecordNotFoundException. To avoid leaking
        // cross-CO information, we only allow platform API users to see the original
        // exception and return a generic API failure for all other API users.
        $this->llog('debug', "User authorization failed: " . $e->getMessage());

        $ApiUsers = TableRegistry::getTableLocator()->get('ApiUsers');

        $priv = $ApiUsers->getUserPrivilege($this->authenticatedUser);
        $apiUserCoId = $this->cache['api_user']['co_id'] ?? null;

        if ($priv === true || ($apiUserCoId !== null && $priv === $apiUserCoId)) {
          // Platform API user, or privileged API user for this CO:
          // let the RecordNotFoundException bubble up.
          throw $e;
        }

        throw new UnauthorizedException(__d('error', 'auth.api.failed'));
      }
      catch(\Exception $e) {
        $this->llog('debug', $e->getMessage());
        // Obfuscate the error message, which is available in the logs
        throw new UnauthorizedException(__d('error', 'auth.api.failed'));
      }
    } else {
      // Certain requests do not require authentication

      if(!empty($auth['external']['user'])) {
        // We have a valid username that is *authenticated* for the current request.
        // Note we haven't checked authorization, but this is how the authorization
        // checks can get the authenticated username.
        $controller->set('vv_user', ['username' => $auth['external']['user']]);
        $this->authenticatedUser = $auth['external']['user'];
        
        if($controllerAuthz) {
          // Don't merge these if statements together! We want to hand off
          // to the controller to determine if authz was met, and if not redirect
          // appropriately. We _don't_ want to call our own calculatePermission().
          if($controller->calculatePermission()) {
            $event->setResult(true);
            return;
          }
        } elseif($this->calculatePermission($request->getParam('action'), $id)) {
          // Authorization successful
          $event->setResult(true);
          return;
        }
        
        if(Configure::read('debug')) {
          // For testing purposes, throw an error, but in production we want to
          // redirect to /login
          if($request->is('ajax') || $request->is('restful')) {
            // Permission denied
            throw new ForbiddenException(__d('error', 'perm'));
          }
          
          $controller->Flash->error("Authorization Failed (RegistryAuthComponent)");
          $this->llog('debug', "calculatePermission return false for action=" . $request->getParam('action') . ", id=" . $id);

          $event->setResult($controller->redirect("/"));
          return;
        }
      }

      if($request->is('ajax') || $request->is('restful')) {
        // Permission denied
        throw new ForbiddenException(__d('error', 'perm'));
      }
      
      // No authentication, redirect to login
      
      // We want to come back to where we started
      $session->write('Auth.target', $request->getRequestTarget());
      
      $event->setResult($controller->redirect("/traffic/prepare-login"));
    }
  }
  
  /**
   * Calculate permissions for this action.
   * 
   * @since  COmanage Registry v5.0.0
   * @param  string $action Action requested
   * @param  int|null  $id     Subject id, if applicable
   * @return bool           true if the action is permitted, false otherwise
   * @throws UnauthorizedException
   */
  
  protected function calculatePermission(string $action, ?int $id=null): bool {
    $perms = $this->calculatePermissions($id);
  
    if(!isset($perms[$action])) {
      throw new UnauthorizedException('Invalid Request (RegistryAuthComponent)');
    }
    
    return $perms[$action];
  }
  
  /**
   * Obtain the permission set for this request.
   *
   * @since  COmanage Registry v5.0.0
   * @param  int    $id   Subject ID, if applicable
   * @return array        Array of actions and authorized roles
   */
  
  protected function calculatePermissions(?int $id=null): array {
    // There are, broadly, three types of authnz scenarios:
    //  (1) Standard web request and web server brokered authentication
    //  (2) Standard REST API request, using Registry managed API Keys
    //  (3) AJAX REST API request, used by the web frontend to access the REST API
    //      using the session cookie for authentication

    $controller = $this->getController();

    // What's our request context?
    $context = $controller->getRequest()->is('ajax-api')
               ? 'api-ajax'
               : ($controller->getRequest()->is('restful')
                  ? 'api-ms'
                  : 'ui');

    $ret = [];
    
    // Get the action
    $reqAction = $controller->getRequest()->getParam('action');
    
    // This will need to be prefixed to the model, if set
    $pluginName = $controller->getPlugin();
    
    /** var string $modelsName */
    $modelsName = ($pluginName ? "$pluginName." : "") . $controller->getName();
    /** var Cake\ORM\Table $table */
    $table = $controller->getTableLocator()->get($modelsName);
    

    // Determine the characteristics of the current user, which map to authorizations
    $currentAuthz = [
      // Do we have an authenticated user? This could be a regular user or an API User.
      'authenticatedUser' => (bool)$this->getAuthenticatedUser(),

      // Is this a regular user who is a Platform Administrator?
      'platformAdmin' => $this->isPlatformAdmin(),

      // Is this a regular user who is a CO Administrator?
      'coAdmin' => $this->isCoAdmin($controller->getCOID()),

      // Is this a regular user who is a CO Member?
      'coMember' => $this->isCoMember($controller->getCOID()),

      // Is this regular user an Approver? (Calculated below)
      'approver' => false,

      // Is this regular user attempting to manipulate their own record?
      'self' => $this->isSelf($controller->getCOID(), $id),

      // Is this an API User that a Platform-level Privileged API User?
      'platform' => $this->isPlatformApiUser(),

      // Is this an API User that is Privileged in the current CO?
      'privileged' => $this->isPrivilegedApiUser($controller->getCOID()),

      // Is this an API User, regardless of level of privilege?
      'unprivileged' => ($this->authenticatedApiUser
                         && !empty($this->cache['api_user']['co_id'])
                         && $this->cache['api_user']['co_id'] == $controller->getCOID())
    ];

    // Is the user an approver for the current Petition?
    // In order to calculate this we need to have a Petition ID. This will primarily
    // come from the URL in the form /petitions/view/{id}, but we'll also accept a
    // petition_id in the query parameter. (It's not ideal to hardcode a Controller
    // like this, but Approvers are something of a special case and we don't have a
    // better approach at the moment.)
    $petitionId = null;

    if($modelsName == 'Petitions' 
       && in_array($reqAction, ['continue', 'view'])
       && !empty($controller->getRequest()->getParam('pass.0'))) {
      $petitionId = $controller->getRequest()->getParam('pass.0');
    } elseif(!empty($controller->getRequest()->getQuery('petition_id'))) {
      $petitionId = $controller->getRequest()->getQuery('petition_id');
    }

    $currentAuthz['approver'] = !empty($petitionId) ? $this->isApprover((int)$petitionId) : false;
    
    // Is this record read only?
    $readOnly = false;
    
    // Can this record be deleted?
    $canDelete = true;
    
    // Pull the table's permission definitions
    $permissions = $this->getTablePermissions($table, $id, $context);

    // Use the standard (web UI) definitions
    
    if($id) {
      $readOnlyActions = ['view'];
      
      // Pull the record so we can interrogate it

      // Get the record along with the contains
      // We use findById() rather than get() so we can apply subsequent
      // query modifications via traits. We set archived to true so we can
      // retrieve archived records via ChangelogBehavior.
      $query = $table->findById($id)
                     ->applyOptions(['archived' => true]);

      // QueryModificationTrait
      $reqActionCapitlize = ucfirst($reqAction) ;
      $getActionMethod = "get{$reqActionCapitlize}Contains";
      if(method_exists($table, $getActionMethod) && $table->$getActionMethod()) {
        $query = $query->contain($table->$getActionMethod());
      }

      // Pull the current record
      // This may throw Cake\Datasource\Exception\RecordNotFoundException,
      // which we let bubble up
      $obj = $query->firstOrFail();
      
      if(method_exists($obj, "isReadOnly")) {
        $readOnly = $obj->isReadOnly();
        
        if(!empty($permissions['readOnly'])) {
          // Merge in controller specific actions permitted on read only entities
          $readOnlyActions = array_merge($readOnlyActions, $permissions['readOnly']);
        }
      }
      
      if(method_exists($obj, "canDelete")) {
        $canDelete = $obj->canDelete();
      }
      
      // Permissions for actions that operate over individual entities
      
      foreach($permissions['entity'] as $action => $roles) {
        $ok = false;
        
        if((($action != 'delete' || $canDelete)
            &&
            !$readOnly) || in_array($action, $readOnlyActions)) {
          if(is_array($roles)) {
            // A list of roles authorized to perform this action, see if the
            // current user has any
            foreach($roles as $role) {
              // eg: $role = "platformAdmin", which corresponds to the variables set, above
              if(isset($currentAuthz[$role]) && $currentAuthz[$role]) {
                $ok = true;
                break;
              }
            }
          } elseif($roles === true) {
            // Any authenticated user is permitted
            $ok = true;
          }
        }

        $ret[$action] = $ok;
      }

      if(!empty($permissions['related']['entity'])) {
        foreach($permissions['related']['entity'] as $rtable) {
          $RelatedTable = TableRegistry::getTableLocator()->get($rtable);
          $rpermissions = $this->getTablePermissions($RelatedTable, $id);
          $robj = $obj->get(Inflector::singularize(Inflector::underscore($rtable)));
          $rreadOnlyActions = ['view'];

          // Is this record read only?
          $rreadOnly = false;

          // Can this record be deleted?
          $rcanDelete = true;

          if($robj !== null && method_exists($robj, "isReadOnly")) {
            $rreadOnly = $robj->isReadOnly();

            if(!empty($rpermissions['readOnly'])) {
              // Merge in controller specific actions permitted on read only entities
              $rreadOnlyActions = array_merge($rreadOnlyActions, $rpermissions['readOnly']);
            }
          }

          if($robj !== null &&  method_exists($robj, "canDelete")) {
            $rcanDelete = $robj->canDelete();
          }

          foreach($rpermissions['entity'] as $action => $roles) {
            $ok = false;

            if((($action != 'delete' || $rcanDelete)
                &&
                !$rreadOnly) || in_array($action, $rreadOnlyActions)) {
              if(is_array($roles)) {
                // A list of roles authorized to perform this action, see if the
                // current user has any
                foreach($roles as $role) {
                  // eg: $role = "platformAdmin", which corresponds to the variables set, above
                  if(isset($currentAuthz[$role]) && $currentAuthz[$role]) {
                    $ok = true;
                    break;
                  }
                }
              } elseif($roles === true) {
                // Any authenticated user is permitted
                $ok = true;
              }
            }

            $ret[$rtable][$action] = $ok;
          }
        }
      }
      
      if(!empty($permissions['related']['table'])) {
        foreach($permissions['related']['table'] as $rtable) {
          $RelatedTable = TableRegistry::getTableLocator()->get($rtable);
          $rpermissions = $this->getTablePermissions($RelatedTable, $id);
          
          foreach($rpermissions['table'] as $action => $roles) {
            $ok = false;
            
            if(is_array($roles)) {
              // A list of roles authorized to perform this action, see if the
              // current user has any
              foreach($roles as $role) {
                // eg: $role = "platformAdmin", which corresponds to the variables set, above
                if(isset($currentAuthz[$role]) && $currentAuthz[$role]) {
                  $ok = true;
                  break;
                }
              }
            } elseif($roles === true) {
              // Any authenticated user is permitted
              $ok = true;
            }
            
            $ret[$rtable][$action] = $ok;
          }
        }
      }
    } else {
      // Permissions for actions that operate over tables
      
      foreach($permissions['table'] as $action => $roles) {
        $ok = false;
        
        if(is_array($roles)) {
          // A list of roles authorized to perform this action, see if the
          // current user has any
          foreach($roles as $role) {
            // eg: $role = "platformAdmin", which corresponds to the variables set, above
            if(isset($currentAuthz[$role]) && $currentAuthz[$role]) {
              $ok = true;
              break;
            }
          }
        } elseif($roles === true) {
          // Any authenticated user is permitted
          $ok = true;
        }
        
        $ret[$action] = $ok;
      }
    }
    
    return $ret;
  }
  
  /**
   * Calculate permissions for a Result Set.
   *
   * @since  COmanage Registry v5.0.0
   * @param  ResultSet|PaginatedResultSet $rs Result Set
   * @return array         Array of permissions keyed on record ID
   */
  
  public function calculatePermissionsForResultSet(ResultSet|PaginatedResultSet $rs): array {
    // We return an array since this is intended to be passed to a view
    $ret = [];
    
    // Note these are Cake ORM functions (rewind, current, etc), and not array
    // functions that PHP deprecated in 8.1.0.
    $rs->items()->rewind();
    
    while($rs->items()->valid()) {
      $o = $rs->items()->current();
      
      $ret[ $o->id ] = $this->calculatePermissions($o->id);
      
      $rs->items()->next();
    }
    
    return $ret;
  }

  /**
   * Calculate permissions for use in a view.
   *
   * @param string|null $action Action requested
   * @param int|null $id Subject id, if applicable
   * @return array          Array of permissions, suitable for the view
   * @since  COmanage Registry v5.0.0
   */
  
  public function calculatePermissionsForView(?string $action = null, ?int $id=null): array {
    return $this->calculatePermissions($id);
  }

  /**
   * Obtain the application role of the user for general use in the views
   *
   * @param int|null $coId Current CO ID, if known
   * @return array $appRoles Array of roles
   * @since  COmanage Registry v5.0.0
   */
  
  public function getApplicationUserRoles(?int $coId): array {
    $appUserRoles = [];
    
    // True for platform administrator
    $appUserRoles['platform'] = $this->isPlatformAdmin();
    
    // True for administrator of the current CO
    $appUserRoles['co'] = $this->isCoAdmin($coId);
    
    // TODO: add other application roles such as 'cou' and 'support'
    // See: https://spaces.at.internet2.edu/display/COmanage/Registry+PE+Permissions  
    
    // True if user is authenticated
    $appUserRoles['authuser'] = $this->isAuthenticatedUser();
    // Login Identifier
    $appUserRoles['person_identifier'] = $this->getAuthenticatedUser();
    if ($coId) {
      // Person ID
      $appUserRoles['person_id'] = null;
      
      try {
        $appUserRoles['person_id'] = $this->getPersonID($coId);

        // Person Full Name
        if (!empty($appUserRoles['person_id'])) {
          $Names = TableRegistry::getTableLocator()->get('Names');
          $appUserRoles['person_fullname'] = $Names->primaryName((int)$appUserRoles['person_id'])->full_name;
        }
      }
      catch(\Exception $e) {
        // If there is no authenticated user getPersonID will throw an exception
      }
    }

    return $appUserRoles;
  }
  
  /**
   * Obtain the identifier of the currently authenticated user.
   *
   * @since  COmanage Registry v5.0.0
   * @return string The authenticated user identifier or null if no authenticated user
   */
  
  public function getAuthenticatedUser(): ?string {
    return $this->authenticatedUser;
  }
  
  /**
   * Get permissions suitable for menu rendering, specifically by
   * templates/element/menuMain.php.
   * 
   * @since  COmanage Registry v5.0.0
   * @param  int|null   $coId  Current CO ID, if known
   * @return array        Array of permissions
   */
  
  public function getMenuPermissions(?int $coId): array {
    $permissions = [];
    
    $permissions['platform'] = $this->isPlatformAdmin();

    // Can access the Configuration Dashboard for the current CO
    $permissions['configuration'] = $this->isPlatformAdmin() 
                                    || $this->isCoAdmin($coId);
    
    // Can manage Groups in the current CO
    $permissions['groups'] = $this->isPlatformAdmin()
                             || $this->isCoAdmin($coId);
    
    // Can manage People in the current CO
    $permissions['people'] = $this->isPlatformAdmin()
                             || $this->isCoAdmin($coId);
    
    return $permissions;
  }

  /**
   * Get the menu items contributed by active plugins that the current user
   * may see.
   *
   * A plugin contributes items by implementing, on its plugin class,
   *   registryMenuItems(RegistryAuthComponent $auth, ?int $coId): array
   * returning items keyed by placement: 'main' (CO main menu), 'configuration'
   * (CO configuration page) and 'platform' (platform menu, shown only in the
   * COmanage CO). Each item is an array with 'label', 'icon', optional
   * 'iconClass', 'controller', 'action', and 'visible', the plugin's answer
   * to whether the current user may see the item in the current CO. Plugins
   * without the method contribute nothing. The method is optional rather than
   * an interface so a plugin still loads into a Registry without this hook.
   *
   * @since  COmanage Registry v5.3.0
   * @param  int|null $coId Current CO ID, if known
   * @return array          Visible items keyed by placement, each with its plugin name and a plain text label escaped for HTML
   */

  public function getPluginMenuItems(?int $coId): array {
    if(isset($this->cache['pluginMenuItems'][$coId])) {
      return $this->cache['pluginMenuItems'][$coId];
    }

    $items = [
      'main'          => [],
      'configuration' => [],
      'platform'      => []
    ];

    // Registry adds only active plugins to the plugin collection
    foreach(\Cake\Core\Plugin::getCollection() as $plugin) {
      if(!method_exists($plugin, 'registryMenuItems')) {
        continue;
      }

      foreach($plugin->registryMenuItems($this, $coId) as $placement => $pitems) {
        if(!isset($items[$placement])) {
          continue;
        }

        foreach($pitems as $item) {
          if(($item['visible'] ?? false) === true) {
            $items[$placement][] = [
              'label'      => h($item['label']),
              'icon'       => $item['icon'],
              'iconClass'  => $item['iconClass'] ?? null,
              'plugin'     => $plugin->getName(),
              'controller' => $item['controller'],
              'action'     => $item['action']
            ];
          }
        }
      }
    }

    $this->cache['pluginMenuItems'][$coId] = $items;

    return $items;
  }
  
  /**
   * Obtain the Person ID of the currently authenticated user for the specified CO.
   * An Exception will be thrown if there is no currently authenticated user, however
   * null will be returned if there is a user, but they are not in the requested CO.
   * 
   * @since  COmanage Registry v5.0.0
   * @param  int    $coId   CO ID
   * @throws RuntimeException
   * @throws RecordNotFoundException
   */

  public function getPersonID(int $coId): ?int {
    if(!isset($this->cache['personId'][$coId])) {
      // We first need an authenticated Identifier, and it can't be for an API user.

      if(empty($this->authenticatedUser)) {
        throw new \RuntimeException("RegistryAuthComponent:getPersonID No authenticated user");
      }

      if($this->authenticatedApiUser) {
        throw new \RuntimeException("RegistryAuthComponent::getPersonID Current user is an API user");
      }

      $Identifiers = TableRegistry::getTableLocator()->get('Identifiers');

      try {
        $personId = (int)$Identifiers->lookupPersonByLogin($coId, $this->authenticatedUser);
      } catch(RecordNotFoundException) {
        $personId = null;
      } finally {
        $this->cache['personId'][$coId] = $personId;
      }
    }

    return $this->cache['personId'][$coId];
  }
  
  /**
   * Obtain the set of permissions as provided by the table.
   *
   * @since  COmanage Registry v5.0.0
   * @param  table  $table    Cake Table
   * @param  int    $id       Entity ID, if applicable
   * @param  string $context  Request context: ui, api-ajax, api-ms
   * @return array            Table permissions
   */
  
  public function getTablePermissions($table, ?int $id, string $context='ui'): array {
    $p = $table->getPermissions();
    
    if(is_callable($p)) {
      $controller = $this->getController();
      $request = $controller->getRequest();
      
      return $p($request, $this, $id, $context);
    } else {
      return $p[$context];
    }
  }
  
  /**
   * Determine if the current user is an administrator (CMP/CO/COU) for the
   * provided identifier. Note that the identifier is not bound to any
   * particular CO, this function will return true if the user is an
   * administrator in any CO for which the subject identifier has an associated
   * Person record.
   *
   * @since  COmanage Registry v5.0.0
   * @param  string $identifier Identifiers
   * @return bool               true if the current user is an administrator over $identifier, false otherwise
   */
  
  public function isAdminForIdentifier(string $identifier): bool {
    if(!isset($this->cache['isAdminForIdentifier'][$identifier])) {
      $this->cache['isAdminForIdentifier'][$identifier] = false;
      
      if($this->isPlatformAdmin()) {
        // Platform Admins are admins for every identifier
        $this->cache['isAdminForIdentifier'][$identifier] = true;
      } else {
        // Map $identifier to a set of People. Note we may be crossing COs when
        // we do this. Note for now we only examine login identifiers since this
        // is largely in support of the AuthenticationEvents index view, but
        // there may be different use cases in the future.
        
        $Identifiers = TableRegistry::getTableLocator()->get('Identifiers');
        
        $identifiers = $Identifiers->find('all')
                                   ->where([
                                     'Identifiers.identifier' => $identifier,
                                     'Identifiers.status'     => SuspendableStatusEnum::Active,
                                     'Identifiers.login'      => true,
                                     'Identifiers.person_id IS NOT NULL'
                                   ])
                                   ->contain(['People' => 'Cos'])
                                   ->all();
        
        foreach($identifiers as $i) {
          if(!empty($i->person->co_id) 
             && $this->isCoAdmin($i->person->co_id)) {
            // If the current user is an admin for this Person we're done
            $this->cache['isAdminForIdentifier'][$identifier] = true;
            break;
          }
        }
      }
    }
    
    return $this->cache['isAdminForIdentifier'][$identifier];
  }
  
  /**
   * Determine if the current user is an API user.
   *
   * @since  COmanage Registry v5.0.0
   * @return bool True if the current user is an API user
   */
  
  public function isApiUser(): bool {
    return $this->authenticatedApiUser;
  }

  /**
   * Determine if the current user is an approver for the specified Petition.
   * 
   * @since  COmanage Registry v5.2.0
   * @param  int  $petitionId Petition ID
   * @return bool             true if the current user is an Approver, false otherwise
   */

  public function isApprover(int $petitionId): bool {
    if(!isset($this->cache['isApprover'][$petitionId])) {
      $this->cache['isApprover'][$petitionId] = false;

      if(!$this->isApiUser() && $this->isAuthenticatedUser()) {
        // We need to map the authenticated user to a Person in the same CO as the Petition

        $Petitions = TableRegistry::getTableLocator()->get('Petitions');
        $Identifiers = TableRegistry::getTableLocator()->get('Identifiers');

        // Pull the Petition to find its CO
        $petition = $Petitions->get($petitionId, contain: ['EnrollmentFlows']);

        try {
          // Map the authenticated user to a Person ID
          $personId = $Identifiers->lookupPersonByLogin(
            coId:       $petition->enrollment_flow->co_id, 
            identifier: $this->authenticatedUser
          );

          // Finally determine if the Person ID is an approver for the flow
          $this->cache['isApprover'][$petitionId] = $Petitions->isApproverForFlow(
            id:       $petition->id,
            personId: $personId
          );
        }
        catch(RecordNotFoundException $e) {
          // This is an unregistered user running a Petition, just ignore this exception
        }
      }
    }

    return $this->cache['isApprover'][$petitionId];
  }
  
  /**
   * Determine if the current user is authenticated.
   *
   * @since  COmanage Registry v5.0.0
   * @return bool True if the current user is authenticated
   */
  
  public function isAuthenticatedUser(): bool {
    return !empty($this->authenticatedUser);
  }
  
  /**
   * Determine if the current user is a CO Administrator.
   *
   * @since  COmanage Registry v5.0.0
   * @param  int  $coId CO ID
   * @return bool       True if the current user is a CO Administrator
   */
  
  public function isCoAdmin(?int $coId): bool {
    // We might get called in some contexts without a coId, in which case there
    // are no CO Admins.
    
    if(!$coId) {
      return false;
    }
    
    if(!isset($this->cache['isCoAdmin'][$coId])) {
      $this->cache['isCoAdmin'][$coId] = false;
      
      if(!$this->isApiUser() && $this->isAuthenticatedUser()) {
        $this->cache['isCoAdmin'][$coId] = $this->isIdentifierAdmin(identifier: $this->authenticatedUser, coId: $coId);
      }
    }
    
    return $this->cache['isCoAdmin'][$coId];
  }

  /**
   * Determine if the current user is a member of the specified CO.
   *
   * @since  COmanage Registry v5.0.0
   * @param  int|null $coId CO ID
   * @return bool     true if the current user is a CO Administrator
   */
  
  public function isCoMember(?int $coId): bool {
    // We might get called in some contexts without a coId, in which case there
    // are no members.
    
    if(!$coId) {
      return false;
    }
    
    if(!isset($this->cache['isCoMember'][$coId])) {
      $this->cache['isCoMember'][$coId] = false;
      
      if(!$this->isApiUser() && $this->isAuthenticatedUser()) {
        $Cos = TableRegistry::getTableLocator()->get('Cos');
        
        $memberCos = $Cos->getCosForIdentifier($this->authenticatedUser);
        
        $this->cache['isCoMember'][$coId] = isset($memberCos[$coId]);
      }
    }
    
    return $this->cache['isCoMember'][$coId];
  }
  /**
   * Determine if the current user is a CO or COU Administrator within a CO.
   *
   * @since  COmanage Registry v5.3.0
   * @param  int  $coId CO ID
   * @return bool       True if the current user is a CO or COU Administrator for the specified CO
   */
  
  public function isCoOrCouAdmin(int $coId): bool {
    // First check if the current user is a CO Admin

    if($this->isCoAdmin($coId)) {
      return true;
    }

    // If not, pull the set of COUs within $coId (order and hierarchy doesn't matter
    // since we're going to loop through all of them) and then see if the current
    // user is a member of any of them.

    $personId = $this->getPersonId($coId);
    
    if($personId) {
      $CousTable = TableRegistry::getTableLocator()->get('Cous');

      $cous = $CousTable->find()->where(['co_id' => $coId])->all();

      foreach($cous as $cou) {
        // Find the Admin Group ID for this COU. This will throw an Exception if
        // the Admin Group isn't found, but there should always be an Admin Group.
        $gid = $CousTable->Groups->getAdminGroupId(coId: $coId, couId: $cou->id);

        // See if this Person is a member of the Admin Group
        if($CousTable->Groups->GroupMembers->isMember(
          groupId: $gid, 
          personId: $personId
        )) {
          return true;
        }
      }
    }

    return false;
  }

  /**
   * Determine if an identifier represents an administrator in the specified CO.
   *
   * @since  COmanage Registry v5.0.0
   * @param  string $identifier Identifier
   * @param  int    $coId       CO ID
   * @return bool               true if the identifier represent an administrator, false otherwise
   */

  protected function isIdentifierAdmin(string $identifier, int $coId): bool {
    $Cos = TableRegistry::getTableLocator()->get('Cos');
    
    // First see if this Identifier is a login Identifier in the requested CO
    // This is similar to CosTable::getCosForIdentifier, see also getPersonId above
    $identifiers = $Cos->People
                       ->Identifiers
                       ->find('all')
                       ->where([
                         'Identifiers.identifier' => $identifier,
                         'Identifiers.status'     => SuspendableStatusEnum::Active,
                         'Identifiers.login'      => true,
                         'Identifiers.person_id IS NOT NULL'
                       ])
                       ->contain(['People' => 'Cos'])
                       ->all();
    
    foreach($identifiers as $i) {
      // Both the Person and the CO must be active
      if($i->person && $i->person->isActive() 
         && $i->person->co->status == TemplateableStatusEnum::Active
         && $i->person->co->id == $coId) {
        // We found a Person in this CO, now see if it's an admin
        // (for which we'll need the admin group)
        $adminGroup = $Cos->Groups->find(
          type: 'adminGroup',
          co_id: $i->person->co_id
        )->firstOrFail();
        
        return $Cos->Groups->GroupMembers->isMember(groupId: $adminGroup->id, personId: $i->person->id);
      }
    }
    
    return false;
  }
  
  /**
   * Determine if the current user is a Platform Administrator.
   *
   * @since  COmanage Registry v5.0.0
   * @return bool True if the current user is a Platform Administrator
   */
  
  public function isPlatformAdmin(): bool {
    if(!isset($this->cache['isPlatformAdmin'])) {
      $this->cache['isPlatformAdmin'] = false;
      
      if(!$this->isApiUser() && $this->isAuthenticatedUser()) {
        $Cos = TableRegistry::getTableLocator()->get('Cos');
        
        // Find the COmanage CO
        $COmanageCO = $Cos->find('COmanageCO')->firstOrFail();
        
        $this->cache['isPlatformAdmin'] = $this->isIdentifierAdmin(identifier: $this->authenticatedUser, coId: $COmanageCO->id);
      }
    }
    
    return $this->cache['isPlatformAdmin'];
  }

  /**
   * Determine if the current user is a Platform-level Privileged API User.
   *
   * @since  COmanage Registry v5.3.0
   * @return bool True if the current user is a Platform-wide Privileged API User
   */
  
  public function isPlatformApiUser(): bool {
    if(!isset($this->cache['isPlatformApi'])) {
      $this->cache['isPlatformApi'] = false;
      
      if($this->isApiUser()) {
        $ApiUsers = TableRegistry::getTableLocator()->get('ApiUsers');
        
        $this->cache['isPlatformApi'] = ($ApiUsers->getUserPrivilege($this->authenticatedUser) === true);
      }
    }
    
    return $this->cache['isPlatformApi'];
  }

  /**
   * Determine if the current user is a Privileged API User in the specified CO.
   *
   * @since  COmanage Registry v5.3.0
   * @param  int  $coId CO ID
   * @return bool       True if the current user is a Platform Administrator
   */
  
  public function isPrivilegedApiUser(?int $coId): bool {
    if(!$coId) {
      return false;
    }

    if(!isset($this->cache['isPrivilegedApi'][$coId])) {
      $this->cache['isPrivilegedApi'][$coId] = false;
      
      if($this->isApiUser()) {
        $ApiUsers = TableRegistry::getTableLocator()->get('ApiUsers');

        $priv = $ApiUsers->getUserPrivilege($this->authenticatedUser);
        
        $this->cache['isPrivilegedApi'][$coId] = ($priv === true || $priv === $coId);
      }
    }
    
    return $this->cache['isPrivilegedApi'][$coId];
  }

  /**
   * Determine if the current user is acting as themselves within the specified CO.
   *
   * @since  COmanage Registry v5.1.0
   * @param  int|null $coId CO ID
   * @param  int|null $id   ID
   * @return bool           True if the current user is acting as themselves
   */

  public function isSelf(?int $coId, ?int $id): bool {
    try {
      // We might get called in some contexts without a coId, in which case there
      // are no members.

      if(!$coId
        || empty($this->cache['isCoMember'][$coId])
        // API Users can't be self and getPersonID() will throw errors if called by one
        || $this->isApiUser()
      ) {
        return false;
      }

      if(isset($this->cache['isSelf'][$coId])) {
        return $this->cache['isSelf'][$coId];
      }

      $this->cache['isSelf'][$coId] = false;

      $Table = $this->getController()->getCurrentTable();
      $personId = $this->getPersonID($coId);

      // Our initial use case only supportes ApplicationStates, so we require $id

      if($id) {
        // Find the person_id associated with the requested record. For now we require
        // a direct foreign key to person_id, ultimately we'll need to extend this to
        // person_role_id.

        // We don't set archived => true here since we don't currently have a use case
        // for retrieving archive records.
        $entity = $Table->get($id);

        if(!empty($entity->person_id) && $entity->person_id == $personId) {
          $this->cache['isSelf'][$coId] = true;
        }
      }

      return $this->cache['isSelf'][$coId];
    }
    catch(\Exception $e) {
      // Generic catchall since, eg, $modelTable doesn't know how to handle plugins
      $this->llog('error', $e->getMessage());
      
      return false;
    }
  }
}