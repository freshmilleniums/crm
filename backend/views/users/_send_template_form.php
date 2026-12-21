<?php

use yii\helpers\Html;
use yii\bootstrap4\ActiveForm;
use kartik\select2\Select2;
use yii\helpers\Url;
use backend\widgets\tinymce\TinyMceWidget;
use kartik\file\FileInput;

/* @var $this yii\web\View */
/* @var $employee backend\models\User */
/* @var $templatesList array */
?>

<div class="send-template-form">

    <?php $form = ActiveForm::begin([
        'id'     => 'send-template-form',
        'action' => Url::to(['templates/send-to-employee']),
        'options'=> ['data-pjax' => false, 'enctype' => 'multipart/form-data'],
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

    <div class="form-group" id="send-template-files-group" style="display: none;">
        <label class="control-label">Attachments</label>
        <?php // Empty value: tells the server that file selection was submitted (even if everything is unchecked) ?>
        <?= Html::hiddenInput('template_document_ids[]', '') ?>
        <div id="send-template-docs" class="task-document-tiles mb-2"></div>
        <small class="text-muted d-block mb-2" id="send-template-docs-hint">
            Checked template files will be sent. Uncheck to exclude.
        </small>
        <?= FileInput::widget([
            'name'          => 'extra_files[]',
            'options'       => ['multiple' => true, 'id' => 'send-template-extra-files'],
            'pluginOptions' => [
                'showUpload'            => false,
                'allowedFileExtensions' => ['jpg', 'jpeg', 'gif', 'png', 'pdf', 'doc', 'docx', 'odt', 'txt', 'xlsx', 'xls', 'csv', 'zip'],
                'fileActionSettings'    => ['showZoom' => true],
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
var sendTemplateIcons = {
    pdf:         'fas fa-file-pdf text-danger',
    spreadsheet: 'fas fa-file-excel text-success',
    archive:     'fas fa-file-archive text-secondary',
    document:    'fas fa-file text-secondary',
    other:       'fas fa-file text-secondary'
};

// Template files with checkboxes: unchecked file is not sent
function renderSendTemplateDocs(docs) {
    var \$list = \$('#send-template-docs').empty();

    docs.forEach(function(d) {
        var inputId = 'send-template-doc-' + d.id;

        var \$link = \$('<a></a>').addClass('task-document-preview')
            .attr({href: d.url, target: '_blank', title: d.name});
        if (d.type === 'image') {
            \$('<img>').attr({src: d.url, alt: ''}).appendTo(\$link);
        } else {
            \$('<i></i>').addClass(sendTemplateIcons[d.type] || sendTemplateIcons.other).appendTo(\$link);
        }

        var \$check = \$('<div></div>').addClass('form-check')
            .append(\$('<input>').addClass('form-check-input')
                .attr({type: 'checkbox', name: 'template_document_ids[]', id: inputId, value: d.id, checked: true}))
            .append(\$('<label></label>').addClass('form-check-label')
                .attr({'for': inputId, title: d.name}).text(d.name));

        \$('<div></div>').addClass('task-document-tile').append(\$link, \$check).appendTo(\$list);
    });

    \$('#send-template-docs-hint').toggle(docs.length > 0);
}

\$('#send-template-select').on('change', function() {
    var templateId = \$(this).val();
    var group = \$('#send-template-body-group');
    var filesGroup = \$('#send-template-files-group');
    var editor = tinymce.get('send-template-body');

    if (!templateId) {
        group.hide();
        filesGroup.hide();
        \$('#send-template-docs').empty();
        if (editor) { editor.setContent(''); }
        return;
    }

    \$.getJSON('$renderedBodyUrl', { id: templateId, userId: {$employee->id} }, function(res) {
        if (!res.success) { toastr.error(res.message); return; }
        group.show();
        renderSendTemplateDocs(res.documents || []);
        filesGroup.show();
        var ed = tinymce.get('send-template-body');
        if (ed) { ed.setContent(res.body); } else { \$('#send-template-body').val(res.body); }
    });
});
", \yii\web\View::POS_READY);
?>