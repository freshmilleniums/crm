<?php

namespace common\services;

use Yii;
use common\models\Template;
use common\models\UserSentTemplate;
use backend\models\User;
use backend\models\Chat;
use backend\models\ChatMessage;
use backend\models\ChatParticipant;
use backend\models\ChatMessageAttachment;

class TemplateSendService
{
    /**
     * Send template to employee, save history, send email, send chat message
     *
     * @param Template $template
     * @param int $employeeId
     * @param int $sentBy
     * @return array ['success' => bool, 'message' => string]
     */
    public function send(Template $template, int $employeeId, int $sentBy, ?string $editedBody = null): array
    {
        $employee = User::findOne($employeeId);

        if (!$employee) {
            return ['success' => false, 'message' => 'Employee not found'];
        }

        $replaced = $template->replaceMacros($employeeId);
        $subject  = $replaced['subject'];
        $body     = $replaced['body'];

        // Body edited in the send form already has macros replaced
        if ($editedBody !== null) {
            $body = $this->sanitizeBody($editedBody);

            if (trim(strip_tags($body)) === '') {
                return ['success' => false, 'message' => 'Message body is empty'];
            }
        }

        $transaction = Yii::$app->db->beginTransaction();

        try {
            $record          = UserSentTemplate::createFromTemplate($template, $employeeId, $sentBy);
            $record->subject = $subject;
            $record->body    = $body;

            if (!$record->save()) {
                throw new \Exception('Failed to save sent template record');
            }

            $files     = $this->getTemplateFiles($template);
            $emailSent = (new EmployeeMailService())->send($employee, $subject ?: $template->title, $body, $files);
            $chatSent  = $this->sendChatMessage($employee, $body, $sentBy, $files);

            $transaction->commit();

            return [
                'success' => true,
                'message' => 'Template sent successfully',
                'email'   => $emailSent,
                'chat'    => $chatSent,
            ];

        } catch (\Exception $e) {
            $transaction->rollBack();
            Yii::error('TemplateSendService error: ' . $e->getMessage());

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Lightweight HTML cleanup for edited body: allowed tags only, no event handlers, no javascript: links
     * @param string $html
     * @return string
     */
    private function sanitizeBody(string $html): string
    {
        $allowedTags = '<p><br><b><strong><i><em><u><s><ul><ol><li><a><h1><h2><h3><h4><span><div><table><thead><tbody><tr><td><th>';

        $html = strip_tags($html, $allowedTags);

        // Clean attributes inside tags only, plain text stays untouched
        $html = preg_replace_callback('/<[^>]+>/', function ($match) {
            $tag = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $match[0]);

            return preg_replace('/(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2/i', '$1="#"', $tag);
        }, $html);

        return $html;
    }

    /**
     * Collect template documents as disk-based files
     * @param Template $template
     * @return array [['path' => ..., 'name' => ..., 'mime' => ...], ...]
     */
    private function getTemplateFiles(Template $template): array
    {
        $files = [];

        foreach ($template->documents as $doc) {
            $path = $doc->getFilePath();

            if ($path && is_file($path)) {
                $files[] = [
                    'path' => $path,
                    'name' => $doc->getFileName(),
                    'mime' => mime_content_type($path) ?: 'application/octet-stream',
                ];
            }
        }

        return $files;
    }

    /**
     * Convert template HTML to plain chat text, keeping line breaks
     * @param string $html
     * @return string
     */
    private function htmlToChatText(string $html): string
    {
        $text = preg_replace('/<br\s*\/?>|<\/p>|<\/div>|<\/li>/i', "\n", $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /**
     * Add files to chat message as attachments and update message type
     * @param ChatMessage $message
     * @param array $files
     */
    private function attachFilesToMessage(ChatMessage $message, array $files): void
    {
        $hasImages = false;
        $hasFiles  = false;

        foreach ($files as $file) {
            $attachment = ChatMessageAttachment::createFromFile($message, $file['path'], $file['name']);

            if (!$attachment) {
                continue;
            }

            if ($attachment->isImage()) {
                $hasImages = true;
            } else {
                $hasFiles = true;
            }
        }

        if ($hasFiles) {
            $message->updateAttributes(['message_type' => ChatMessage::MESSAGE_TYPE_FILE]);
        } elseif ($hasImages) {
            $message->updateAttributes(['message_type' => ChatMessage::MESSAGE_TYPE_IMAGE]);
        }
    }

    /**
     * Send message to employee chat
     */
    private function sendChatMessage(User $employee, string $body, int $sentBy, array $files = []): bool
    {
        try {
            $chat = Chat::findOne([
                'type'        => Chat::TYPE_EMPLOYEE,
                'employee_id' => $employee->id,
            ]);

            if (!$chat) {
                $chat              = new Chat();
                $chat->type        = Chat::TYPE_EMPLOYEE;
                $chat->employee_id = $employee->id;

                if (!$chat->save()) {
                    throw new \Exception('Failed to create employee chat');
                }

                $participant          = new ChatParticipant();
                $participant->chat_id = $chat->id;
                $participant->user_id = $employee->id;
                $participant->save();

                if ($employee->task_manager_id) {
                    $taskManagerParticipant          = new ChatParticipant();
                    $taskManagerParticipant->chat_id = $chat->id;
                    $taskManagerParticipant->user_id = $employee->task_manager_id;
                    $taskManagerParticipant->save();
                }
            }

            $senderParticipant = ChatParticipant::findOne([
                'chat_id' => $chat->id,
                'user_id' => $sentBy,
                'left_at' => null,
            ]);

            // Phone operator is not added to employee chat, only his message is stored
            $senderRole = key(Yii::$app->authManager->getRolesByUser($sentBy));

            if (!$senderParticipant && $senderRole !== 'phone-operator') {
                $p          = new ChatParticipant();
                $p->chat_id = $chat->id;
                $p->user_id = $sentBy;
                $p->save();
            }

            $message               = new ChatMessage();
            $message->chat_id      = $chat->id;
            $message->sender_id    = $sentBy;
            $message->message_text = $this->htmlToChatText($body);
            $message->message_type = ChatMessage::MESSAGE_TYPE_TEXT;

            if (!$message->save()) {
                return false;
            }

            // Show template documents as chat message attachments
            if (!empty($files)) {
                $this->attachFilesToMessage($message, $files);
            }

            return true;

        } catch (\Exception $e) {
            Yii::error('Chat send failed for user ' . $employee->id . ': ' . $e->getMessage());
            return false;
        }
    }
}