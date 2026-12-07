<?php

use yii\helpers\Html;
use yii\bootstrap4\ActiveForm;
use kartik\select2\Select2;
use yii\helpers\Url;
use backend\widgets\tinymce\TinyMceWidget;

/* @var $this yii\web\View */
/* @var $employee backend\models\User */
/* @var $templatesList array */
?>

<div class="send-template-form">

    <?php $form = ActiveForm::begin([
        'id'     => 'send-template-form',
        'action' => Url::to(['templates/send-to-employee']),
        'options'=> ['data-pjax' => false],
    ]); ?>

    <?= Html::hiddenInput('employee_id', $employee->id) ?>

    <div class="form-group">
        <label class="control-label">Employee</label>
        <input type="text"
               class="form-control"
               value="<?= Html::encode($employee->getFullName()) ?>"
               disabled>
    </div>

    <div class="form-group">
        <label class="control-label">Template</label>
        <?= Select2::widget([
            'name'          => 'template_id',
            'data'          => $templatesList,
            'options'       => [
                'placeholder' => 'Select template...',
                'id'          => 'send-template-select',
            ],
            'pluginOptions' => [
                'allowClear' => true,
            ],
        ]) ?>
    </div>

    <div class="form-group" id="send-template-body-group" style="display: none;">
        <label class="control-label">Message</label>
        <?= TinyMceWidget::widget([
            'name'          => 'body',
            'options'       => ['rows' => 10, 'id' => 'send-template-body'],
            'clientOptions' => [
                'height'     => 300,
                'menubar'    => false,
                'plugins'    => ['advlist', 'autolink', 'lists', 'link', 'code'],
                'toolbar'    => 'undo redo | bold italic underline | alignleft aligncenter alignright | bullist numlist | link | removeformat',
                'content_style' => 'body { font-family: Arial, sans-serif; font-size: 14px; line-height: 1.5; }',
            ],
        ]) ?>
    </div>

    <?php if (!empty($sendAsTaskManager)): ?>
        <div class="form-group">
            <label class="control-label">Send as</label>
            <?= Html::dropDownList('send_as', 'me', [
                'me'           => 'Me',
                'task_manager' => trim($sendAsTaskManager->first_name . ' ' . $sendAsTaskManager->last_name) . ' (Task Manager)',
            ], [
                'class' => 'form-control',
            ]) ?>
        </div>
    <?php endif; ?>

    <div class="form-group text-right">
        <?= Html::button('Send Template', [
            'class' => 'btn btn-success send-template-submit-btn',
            'type'  => 'submit',
        ]) ?>
        <?= Html::button('Cancel', [
            'class'        => 'btn btn-secondary ml-2',
            'data-dismiss' => 'modal',
        ]) ?>
    </div>

    <?php ActiveForm::end(); ?>

</div>

<?php
$renderedBodyUrl = Url::to(['templates/rendered-body']);

$this->registerJs("
\$('#send-template-select').on('change', function() {
    var templateId = \$(this).val();
    var group = \$('#send-template-body-group');
    var editor = tinymce.get('send-template-body');

    if (!templateId) {
        group.hide();
        if (editor) { editor.setContent(''); }
        return;
    }

    \$.getJSON('$renderedBodyUrl', { id: templateId, userId: {$employee->id} }, function(res) {
        if (!res.success) { toastr.error(res.message); return; }
        group.show();
        var ed = tinymce.get('send-template-body');
        if (ed) { ed.setContent(res.body); } else { \$('#send-template-body').val(res.body); }
    });
});
", \yii\web\View::POS_READY);
?>