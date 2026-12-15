<?php
namespace App\Service;

use App\Widgets\ClinikoForm\ReturnPolicySettingsRegistry;

if (!defined('ABSPATH')) {
    exit;
}

class PatientFormPayloadSanitizer
{
    /**
     * Normalizes full payload so it can be safely sent to Cliniko.
     */
    public static function sanitizePayload(array $payload): array
    {
        $payload['content'] = self::sanitizeContent($payload['content'] ?? null);
        return $payload;
    }

    /**
     * Cliniko choice answers should only send `selected` when true.
     */
    public static function sanitizeContent($content)
    {
        if (!is_array($content) || !isset($content['sections']) || !is_array($content['sections'])) {
            return $content;
        }

        $protectedFields = array_map('strtolower', ReturnPolicySettingsRegistry::protectedFieldTokens());
        foreach ($content['sections'] as $sectionIndex => $section) {
            if (!is_array($section) || !isset($section['questions']) || !is_array($section['questions'])) {
                continue;
            }

            foreach ($section['questions'] as $questionIndex => $question) {
                if (!is_array($question)) {
                    continue;
                }
                $fieldToken = $question['custom_field_token'] ?? '';
                if (is_string($fieldToken) && in_array(strtolower(trim($fieldToken)), $protectedFields, true)) {
                    unset($question['custom_field_token'], $question['patient_field_connection']);
                    $section['questions'][$questionIndex] = $question;
                }

                $type = strtolower((string) ($question['type'] ?? ''));
                $required = !empty($question['required']);

                if (
                    !$required
                    && in_array($type, ['text', 'textarea', 'paragraph'], true)
                    && array_key_exists('answer', $question)
                    && trim((string) $question['answer']) === ''
                ) {
                    unset($question['answer']);
                }

                if (!in_array($type, ['radiobuttons', 'checkboxes'], true)) {
                    $section['questions'][$questionIndex] = $question;
                    continue;
                }

                if (isset($question['answers']) && is_array($question['answers'])) {
                    foreach ($question['answers'] as $answerIndex => $answer) {
                        if (!is_array($answer)) {
                            continue;
                        }

                        if (array_key_exists('selected', $answer) && $answer['selected'] === false) {
                            unset($answer['selected']);
                            $question['answers'][$answerIndex] = $answer;
                        }
                    }
                }

                if (isset($question['other']) && is_array($question['other'])) {
                    if (array_key_exists('selected', $question['other']) && $question['other']['selected'] === false) {
                        unset($question['other']['selected']);
                        // Cliniko only accepts `other.value` when the Other
                        // option is selected. The API structure includes an
                        // empty value for client-side form state, so remove
                        // it before sending the patient form payload.
                        unset($question['other']['value']);
                    }
                }

                $section['questions'][$questionIndex] = $question;
            }

            $content['sections'][$sectionIndex] = $section;
        }

        return $content;
    }
}
