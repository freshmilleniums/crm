<?php

namespace common\services;

use Yii;
use yii\helpers\Html;
use backend\models\User;
use backend\models\Chat;
use backend\models\ChatMessage;

/**
 * Sends copies of panel messages and templates to employee personal email
 */
class EmployeeMailService
{
    /**
     * Send email to employee personal email
     * @param User $employee
     * @param string $subject
     * @param string $htmlBody
     * @param array $files [['path' => '/abs/path', 'name' => 'file.pdf', 'mime' => 'application/pdf'], ...]
     * @return bool
     */
    public function send(User $employee, string $subject, string $htmlBody, array $files = []): bool
    {
        if (empty($employee->email)) {
            Yii::warning('Employee ' . $employee->id . ' has no email, copy is not sent', 'email');
            return false;
        }

        try {
            $mail = Yii::$app->mailer
                ->compose()
                ->setTo($employee->email)
                ->setSubject($subject)
                ->setHtmlBody($htmlBody)
                ->setTextBody(trim(html_entity_decode(strip_tags($htmlBody), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

            foreach ($files as $file) {
                if (empty($file['path']) || !is_file($file['path'])) {
                    continue;
                }

                $mail->attach($file['path'], [
                    'fileName'    => $file['name'] ?? basename($file['path']),
                    'contentType' => $file['mime'] ?? 'application/octet-stream',
                ]);
            }

            return $mail->send();

        } catch (\Exception $e) {
            Yii::error('Employee email send failed for user ' . $employee->id . ': ' . $e->getMessage(), 'email');
            return false;
        }
    }

    /**
     * Duplicate chat message (with attachments) to employee personal email.
     * Messages written by the employee himself are not duplicated.
     * @param ChatMessage $message message with loaded attachments
     * @param Chat $chat
     * @return bool
     */
    public function sendChatMessageCopy(ChatMessage $message, Chat $chat): bool
    {
        if ($chat->type !== Chat::TYPE_EMPLOYEE || !$chat->employee_id) {
            return false;
        }

        if ((int) $message->sender_id === (int) $chat->employee_id) {
            return false;
        }

        $employee = User::findOne($chat->employee_id);

        if (!$employee) {
            return false;
        }

        $senderName = $message->sender
            ? trim($message->sender->first_name . ' ' . $message->sender->last_name)
            : 'Support';

        $files = [];
        foreach ($message->attachments as $attachment) {
            $files[] = [
                'path' => $attachment->getFilePath(),
                'name' => $attachment->original_name,
                'mime' => $attachment->file_type ?: 'application/octet-stream',
            ];
        }

        $body = (string) $message->message_text !== ''
            ? '<p>' . nl2br(Html::encode($message->message_text)) . '</p>'
            : '<p>Please see the attached files.</p>';

        return $this->send($employee, 'New message from ' . $senderName, $body, $files);
    }
}