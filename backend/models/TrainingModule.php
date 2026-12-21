<?php

namespace backend\models;

use Yii;
use yii\behaviors\TimestampBehavior;

/**
 * TrainingModule model
 *
 * @property int $id
 * @property string $title
 * @property string $content
 * @property int $sort
 * @property int $is_active
 * @property int $passing_score
 * @property int $is_final_task
 * @property string|null $task_title
 * @property string|null $task_subject
 * @property string|null $task_body
 * @property string|null $task_file
 * @property int|null $task_deadline_hours
 * @property int $created_at
 * @property int $updated_at
 */
class TrainingModule extends \yii\db\ActiveRecord
{

    public $file;
    public static function tableName()
    {
        return '{{%training_modules}}';
    }

    public function behaviors()
    {
        return [
            TimestampBehavior::class,
        ];
    }

    public function rules()
    {
        return [
            [['title'], 'required'],
            [['content', 'task_body'], 'string'],
            [['sort', 'is_active', 'passing_score', 'is_final_task', 'task_deadline_hours'], 'integer'],
            [['passing_score'], 'default', 'value' => 80],
            [['is_active'], 'default', 'value' => 1],
            [['sort'], 'default', 'value' => 0],
            [['is_final_task'], 'default', 'value' => 0],
            [['task_title'], 'required', 'when' => function($model) { return (int)$model->is_final_task === 1; },
                'whenClient' => "function(attr, val) { return $('#trainingmodule-is_final_task').is(':checked'); }"],
            [['task_file'], 'string', 'max' => 500],
            [['is_final_task'], 'validateOnlyOneFinalTask'],
            [['title', 'task_title', 'task_subject'], 'string', 'max' => 255],
            [['file'], 'file', 'skipOnEmpty' => true, 'extensions' => 'png, jpg, jpeg, gif, pdf, doc, docx, odt'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'title' => 'Title',
            'content' => 'Content',
            'sort' => 'Sort',
            'is_active' => 'Active',
            'passing_score' => 'Passing Score (%)',
            'created_at' => 'Created',
            'updated_at' => 'Updated',
            'is_final_task'           => 'Final task (no test)',
            'task_title'              => 'Task title',
            'task_subject'            => 'Task subject',
            'task_body'               => 'Task body',
            'task_file'               => 'Attached file path',
            'task_deadline_hours'     => 'Deadline (hours from start)',
        ];
    }

    public function getQuestions()
    {
        return $this->hasMany(TrainingModuleQuestion::class, ['module_id' => 'id'])
            ->orderBy(['sort' => SORT_ASC]);
    }

    public function getQuestionCount()
    {
        return TrainingModuleQuestion::find()
            ->where(['module_id' => $this->id])
            ->count();
    }

    public function validateOnlyOneFinalTask($attribute): void
    {
        if ((int)$this->$attribute !== 1) {
            return;
        }

        $exists = self::find()
            ->where(['is_final_task' => 1])
            ->andWhere(['!=', 'id', $this->id ?? 0])
            ->exists();

        if ($exists) {
            $this->addError($attribute, 'Only one module can be marked as final task. Uncheck the existing one first.');
        }
    }

    /**
     * Macros available in training texts (macro => description)
     * @return array
     */
    public static function getMacrosList()
    {
        return [
            '{{FullName}}' => 'Employee full name',
            '{{FirstName}}' => 'Employee first name',
            '{{LastName}}' => 'Employee last name',
            '{{Email}}' => 'Employee email',
            '{{PhoneNumber}}' => 'Employee phone number',
            '{{CompanyName}}' => 'Company name',
            '{{CurrentDate}}' => 'Current date (m/d/Y)',
        ];
    }

    /**
     * Replace macros in text for a specific employee.
     * By default the result is plain text, escape it on output.
     * With $isHtml = true the values are HTML-encoded, use it for HTML content.
     *
     * @param string|null $text
     * @param \backend\models\User|null $user
     * @param bool $isHtml
     * @return string|null
     */
    public static function applyMacros($text, $user, $isHtml = false)
    {
        if ($text === null || $text === '' || strpos($text, '{{') === false || !$user) {
            return $text;
        }

        $company = \common\models\Companies::findOne(\Yii::$app->params['company_id'] ?? null);

        $firstName = (string)($user->first_name ?? '');
        $lastName = (string)($user->last_name ?? '');

        $replacements = [
            '{{FullName}}' => trim($firstName . ' ' . $lastName),
            '{{FirstName}}' => $firstName,
            '{{LastName}}' => $lastName,
            '{{Email}}' => (string)($user->email ?? ''),
            '{{PhoneNumber}}' => (string)($user->phone_number ?? ''),
            '{{CompanyName}}' => (string)($company->name ?? ''),
            '{{CurrentDate}}' => date('m/d/Y'),
        ];

        if ($isHtml) {
            $replacements = array_map(function ($value) {
                return \yii\helpers\Html::encode($value);
            }, $replacements);
        }

        return str_replace(array_keys($replacements), array_values($replacements), $text);
    }
}