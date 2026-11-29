<?php
/**
 * COmanage Registry Pronouns Table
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

use App\Lib\Enum\LanguageEnum;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;
use Cake\Validation\Validator;

class PronounsTable extends Table {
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
      'default'
    ]
  ];

  /**
   * Perform Cake Model initialization.
   *
   * @since  COmanage Registry v5.0.0
   * @param  array  $config Configuration options passed to constructor
   */
  
  public function initialize(array $config): void {
    // Timestamp behavior handles created/modified updates
    $this->addBehavior('Changelog');
    $this->addBehavior('Log');
    $this->addBehavior('Normalization');
    $this->addBehavior('Timestamp');
    
    $this->setTableType(\App\Lib\Enum\TableTypeEnum::Secondary);
    
    // Define associations
    $this->belongsTo('People');
    $this->belongsTo('ExternalIdentities');
    $this->belongsTo('Types');
    $this->belongsTo('SourcePronouns')
         ->setClassName('Pronouns')
         ->setForeignKey('source_pronoun_id')
         ->setProperty('source_pronoun');
    $this->hasMany('PipelinedPronouns')
         ->setClassName('Pronouns')
         ->setForeignKey('source_pronoun_id')
         ->setProperty('pipelined_pronoun')
         ->setDependent(true)
         ->setCascadeCallbacks(true);
        
    $this->setDisplayField('pronouns');
    
    $this->setPrimaryLink(['external_identity_id', 'person_id']);
    $this->setRequiresCO(true);
    $this->setRedirectGoal('self');
    $this->setRedirectGoal(action: 'delete', goal: 'deleted');
    $this->setAllowLookupPrimaryLink(['unfreeze']);
    $this->setEditContains(['ExternalIdentities', 'SourcePronouns']);
    
    $this->setAutoViewVars([
      'languages' => [
        'type' => 'enum',
        'class' => 'LanguageEnum'
      ],
      'types' => [
        'type' => 'type',
        'attribute' => 'Pronouns.type'
      ]
    ]);
    
    $this->getBehavior('Normalization')->setNormalizableFields([
      'CoreNormalizer.WhitespaceTrimmers' => [
        'pronouns'
      ]
    ]);
    
    $this->setPermissions([
      'ui' => [
        // Actions that operate over an entity (ie: require an $id)
        'entity' => [
          'delete' =>   ['platformAdmin', 'coAdmin'],
          'edit' =>     ['platformAdmin', 'coAdmin'],
          'unfreeze' => ['platformAdmin', 'coAdmin'],
          'view' =>     ['platformAdmin', 'coAdmin'],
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
          'view' =>     ['platformAdmin', 'coAdmin'],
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
    
    $this->registerPrimaryKeyValidation($validator, $this->getPrimaryLinks());
    
    $this->registerStringValidation($validator, $schema, 'pronouns', true);
    
    $validator->add('type_id', [
      'content' => ['rule' => 'isInteger']
    ]);
    $validator->notEmptyString('type_id');
    
    $validator->add('language', [
      'content' => ['rule' => ['inList', LanguageEnum::getConstValues()]]
    ]);
    $validator->allowEmptyString('language');
    
    $validator->add('frozen', [
      'content' => ['rule' => ['boolean']]
    ]);
    $validator->allowEmptyString('frozen');

    $validator->add('source_pronoun_id', [
      'content' => ['rule' => 'isInteger']
    ]);
    $validator->allowEmptyString('source_pronoun_id');
    
    return $validator; 
  }


  /**
   * Save attributes for a given person and optionally their role.
   *
   * @since  COmanage Registry v5.0.0
   * @param int $personId Identifier for the person
   * @param int|null $roleId Identifier for the role (nullable)
   * @param string $parentModel Name of the parent model
   * @param array $fields Array of attributes to save
   * @return bool                True on success, false otherwise
   */
  public function saveAttributeCollectorPetitionAttributes(int $personId, ?int $roleId, string $parentModel, array $fields): bool
  {
    foreach ($fields as $idx => $field) {
      // Pronouns can be optional, but if they are not provided we have to skip save since empty strings are not allowed.
      $value    = $field->value;

      if (
        $field->enrollment_attribute->required !== true
        && ($value === null || trim((string)$value) === '')
      ) {
        continue;
      }

      $pronoun = [
        'person_id'     => $personId,
        'pronouns'      => $value,
        'language'      => $field->enrollment_attribute->attribute_language,
        'type_id'       => $field->enrollment_attribute->attribute_type,
      ];

      $this->saveOrFail($this->newEntity($pronoun));
    }
    return true;
  }
}