<?php
/**
 * COmanage Registry Telephone Numbers Table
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

declare(strict_types = 1);

namespace App\Model\Table;

use Cake\Collection\Collection;
use Cake\Utility\Hash;
use \Cake\ORM\Table;
use \Cake\ORM\TableRegistry;
use \Cake\Validation\Validator;

class TelephoneNumbersTable extends Table {
  use \App\Lib\Traits\AutoViewVarsTrait;
  use \App\Lib\Traits\ChangelogBehaviorTrait;
  use \App\Lib\Traits\CoLinkTrait;
  use \App\Lib\Traits\HistoryTrait;
  use \App\Lib\Traits\LayoutTrait;
  use \App\Lib\Traits\PermissionsTrait;
  use \App\Lib\Traits\PrimaryLinkTrait;
  use \App\Lib\Traits\ProvisionableTrait;
  use \App\Lib\Traits\QueryModificationTrait;
  use \App\Lib\Traits\SearchFilterTrait;
  use \App\Lib\Traits\TableMetaTrait;
  use \App\Lib\Traits\TypeTrait;
  use \App\Lib\Traits\ValidationTrait;

  // Default "out of the box" types for this model. Entries here should be
  // given a default localization in app/resources/locales/*/defaultType.po
  protected $defaultTypes = [
    'type' => [
      'campus',
      'fax',
      'home',
      'mobile',
      'office'
    ]
  ];

  /**
   * Perform Cake Model initialization.
   *
   * @since  COmanage Registry v5.0.0
   * @param  array  $config Configuration options passed to constructor
   */
  
  public function initialize(array $config): void {
    $this->addBehavior('Changelog');
    $this->addBehavior('Log');
    $this->addBehavior('Normalization');
    $this->addBehavior('Timestamp');
    
    $this->setTableType(\App\Lib\Enum\TableTypeEnum::Secondary);
    
    // Define associations
    $this->belongsTo('ExternalIdentities');
    $this->belongsTo('ExternalIdentityRoles');
    $this->belongsTo('Departments');
    $this->belongsTo('Organizations');
    $this->belongsTo('People');
    $this->belongsTo('PersonRoles');
    $this->belongsTo('Types');
    $this->belongsTo('SourceTelephoneNumbers')
         ->setClassName('TelephoneNumbers')
         ->setForeignKey('source_telephone_number_id')
         ->setProperty('source_telephone_number');
    $this->hasMany('PipelinedTelephoneNumbers')
         ->setClassName('TelephoneNumbers')
         ->setForeignKey('source_telephone_number_id')
         ->setProperty('pipelined_telephone_number')
         ->setDependent(true)
         ->setCascadeCallbacks(true);

    $this->setDisplayField('number');
    
    $this->setPrimaryLink([
      'department_id',
      'external_identity_id',
      'external_identity_role_id',
      'organization_id',
      'person_id',
      'person_role_id'
    ]);
    $this->setRequiresCO(true);
    // Models that AcceptCoId should be explicitly added to AppController::beforeFilter()
    $this->setAcceptsCoId(true);
    $this->setRedirectGoal('self');
    $this->setRedirectGoal(action: 'delete', goal: 'deleted');
    $this->setAllowLookupPrimaryLink(['unfreeze']);
    $this->setEditContains(['ExternalIdentities', 'ExternalIdentityRoles', 'SourceTelephoneNumbers']);

    $this->setAutoViewVars([
      'types' => [
        'type' => 'type',
        'attribute' => 'TelephoneNumbers.type'
      ]
    ]);
    
    $this->getBehavior('Normalization')->setNormalizableFields([
      'CoreNormalizer.PunctuationRemovers' => [
        'country_code',
        'area_code',
        'number',
        'extension'
      ],
      'CoreNormalizer.WhitespaceTrimmers' => [
        'country_code',
        'area_code',
        'number',
        'extension'
      ]
    ]);
    
    $this->setPermissions([
      'ui' => [
        // Actions that operate over an entity (ie: require an $id)
        'entity' => [
          'delete' =>   ['platformAdmin', 'coAdmin'],
          'edit' =>     ['platformAdmin', 'coAdmin'],
          'unfreeze' => ['platformAdmin', 'coAdmin'],
          'view' =>     ['platformAdmin', 'coAdmin']
        ],
        // Actions that are permitted on readonly entities (besides view)
        'readOnly' =>   ['unfreeze'],
        // Actions that operate over a table (ie: do not require an $id)
        'table' => [
          'add' =>      ['platformAdmin', 'coAdmin'],
          'index' =>    ['platformAdmin', 'coAdmin'],
          'deleted' =>  ['platformAdmin', 'coAdmin']
        ]
      ],
      'api-ajax' => [
        // Actions that operate over an entity (ie: require an $id)
        'entity' => [
          'delete' =>   ['platformAdmin', 'coAdmin'],
          'edit' =>     ['platformAdmin', 'coAdmin'],
          'view' =>     ['platformAdmin', 'coAdmin']
        ],
        // Actions that operate over a table (ie: do not require an $id)
        'table' => [
          'add' =>      ['platformAdmin', 'coAdmin'],
          'index' =>    ['platformAdmin', 'coAdmin']
        ]
      ],
      'api-ms' => [
        // Actions that operate over an entity (ie: require an $id)
        'entity' => [
          'delete' =>   ['platform', 'privileged'],
          'edit' =>     ['platform', 'privileged'],
          'view' =>     ['platform', 'privileged']
        ],
        // Actions that operate over a table (ie: do not require an $id)
        'table' => [
          'add' =>      ['platform', 'privileged'],
          'index' =>    ['platform', 'privileged']
        ]
      ]
    ]);
  }
  
  /**
   * Callback after model save.
   *
   * @since  COmanage Registry v5.0.0
   * @param  EventInterface  $event   Event
   * @param  EntityInterface $entity  Entity (ie: Co)
   * @param  ArrayObject     $options Save options
   * @return bool                     True on success
   */
    
  public function localAfterSave(\Cake\Event\EventInterface $event, \Cake\Datasource\EntityInterface $entity, \ArrayObject $options): bool {
    $this->recordHistory($entity);
    
    return true;
  }
  
  /**
   * Perform a keyword search.
   *
   * @since  COmanage Registry v5.0.0
   * @param  int    $coId   CO ID to constrain search to
   * @param  string $q      String to search for
   * @param  int    $limit  Search limit
   * @return Array          Array of search results, as from find('all)
   */

  public function search(int $coId, string $q, int $limit) {
    return $this->find()
                ->where(['TelephoneNumbers.number' => $q])
                ->limit($limit)
                ->contain([
                  'People' => 'PrimaryName',
                  'PersonRoles' => [
                    'People' => 'PrimaryName'
                  ]
                ])
                ->all();
  }

  /**
   * Set validation rules.
   * 
   * @since  COmanage Registry v5.0.0
   * @param  Validator $validator Validator
   * @return Validator            Validator
   * @throws InvalidArgumentException
   * @throws RecordNotFoundException
   */
  
  public function validationDefault(Validator $validator): Validator {
    $schema = $this->getSchema();
    
    // We need the current CO ID to dynamically set validation rules according
    // to CoSettings.

    if(!$this->curCoId) {
      throw new \InvalidArgumentException(__d('error', 'coid'));
    }

    $CoSettings = TableRegistry::getTableLocator()->get('CoSettings');

    $settings = $CoSettings->find()->where(['co_id' => $this->curCoId])->firstOrFail();

    $permittedFields = $settings->telephone_number_permitted_fields_array();
    
    $this->registerPrimaryKeyValidation($validator, $this->getPrimaryLinks());
    
    foreach(['country_code', 'area_code', 'number', 'extension'] as $f) {
      if(in_array($f, $permittedFields)) {
        $this->registerStringValidation($validator, $schema, $f, ($f == 'number'));
      }
    }
    
    // We further require Country Code and Area Code to be integers. We don't require
    // this for number or extension because of various formatting marks, such as
    // 555-1212 or x395, or even the use of letters in telephone numbers (800-USA-RAIL).

    $validator->add('country_code', [
      'numeric' => ['rule' => 'isInteger']
    ]);

    $validator->add('area_code', [
      'numeric' => ['rule' => 'isInteger']
    ]);
    
    $this->registerStringValidation($validator, $schema, 'description', false);
    
    $validator->add('type_id', [
      'content' => ['rule' => 'isInteger']
    ]);
    $validator->notEmptyString('type_id');
    
    $validator->add('frozen', [
      'content' => ['rule' => 'boolean']
    ]);
    $validator->allowEmptyString('frozen');

    $validator->add('source_telephone_number_id', [
      'content' => ['rule' => 'isInteger']
    ]);
    $validator->allowEmptyString('source_telephone_number_id');
    
    return $validator; 
  }

  /**
   * Save telephone number attributes.
   *
   * This method saves telephone number attributes for a person or a person's role.
   *
   * @param int $personId The person ID. Required if $parentModel is "Person".
   * @param int|null $roleId The role ID. Required if $parentModel is "PersonRole".
   * @param string $parentModel The parent model, either "Person" or "PersonRole".
   * @param array $fields The attributes to be saved, provided as an array of data.
   * @return bool                 True on success.
   * @throws \InvalidArgumentException If required parameters are missing or invalid.
   * @throws \Cake\ORM\Exception\PersistenceFailedException If saving the entity fails.
   * @since  COmanage Registry v5.1.0
   */
  public function saveAttributeCollectorPetitionAttributes(int $personId, ?int $roleId, string $parentModel, array $fields): bool
  {
    $telephone = [];

    if($parentModel === 'Person') {
      if(empty($personId)) {
        throw new \InvalidArgumentException(__d('error', 'personId'));
      }
      $telephone['person_id'] = $personId;
    } elseif ($parentModel === 'PersonRole') {
      if(empty($roleId)) {
        throw new \InvalidArgumentException(__d('error', 'person_role_id'));
      }
      $telephone['person_role_id'] = $roleId;
    }

    foreach($fields as $fld) {
      $telephone[$fld->column_name] = $fld->value;
      $telephone['type_id'] = $fld->enrollment_attribute->attribute_type;
    }

    $this->saveOrFail($this->newEntity($telephone));

    return true;
  }
}