<?php

namespace App\BusinessLogic;

use App\Models\SmsTemplate;
use App\Contracts\SmsTemplateDetector as SmsTemplateDetectorContract;

class SmsTemplateDetector implements SmsTemplateDetectorContract
{
    /**
     * @param $sms
     * @return SmsTemplate|null
     */
    public function detect($sms): ?SmsTemplate
    {
        $detectedTemplate = $this->getDetectedTemplate($sms);

        if(! $detectedTemplate) {
            return null;
        }

        $smsInformation = $this->extractSmsInformation($detectedTemplate['body'], $sms);

        // A template with a fixed merchant ("Cash Withdrawal") reads it as its {brand}, kept in the SMS's data
        // like any merchant it names
        if ($detectedTemplate['merchant'] !== null && ! isset($smsInformation['brand'])) {
            $smsInformation['brand'] = $detectedTemplate['merchant'];
        }

        return SmsTemplate::make(
            $detectedTemplate['body'],
            $smsInformation,
            $detectedTemplate['direction'],
            $detectedTemplate['transfer'],
            $detectedTemplate['refund'],
        );
    }

    /**
     * @param $template
     * @param $sms
     * @return array
     */
    private function extractSmsInformation($template, $sms): array
    {
        $keys = $this->extractPlaceholdersKeys($template);
        $maskedSmsTemplate = $this->getMaskedSmsTemplate($template);
        preg_match("/{$maskedSmsTemplate}/", $sms, $matchedParts);
        array_shift($matchedParts);

        $smsInformation = [];

        for($i = 0; $i < count($keys); $i++) {
            if(empty($matchedParts[$i])) {
                continue;
            }
            if($keys[$i] == "date") {
                $date = $matchedParts[$i];
                $date = str_replace("/", "-", $date);
                $smsInformation["datetime"] = $date;
            }

            $smsInformation[$keys[$i]] = $matchedParts[$i];
        }

        return $smsInformation;
    }

    /**
     * The first template the message matches, as SmsTemplates reads it.
     *
     * @param $sms
     * @return array{body: string, direction: string, transfer: ?string, merchant: ?string, refund: bool}|null
     */
    private function getDetectedTemplate($sms): ?array
    {
        $detectedTemplate = null;

        // Multi-line templates go first, so a block of lines is read as one message
        $templates = SmsTemplates::all()
            ->sortByDesc(fn (array $template) => SmsTemplates::lines($template['body']));

        foreach($templates as $template) {
            $maskedSmsTemplate = $this->getMaskedSmsTemplate($template['body']);

            if(preg_match("/{$maskedSmsTemplate}/", $sms)) {
                $detectedTemplate = $template;
                break;
            }
        }

        return $detectedTemplate;
    }

    /**
     * @param $string
     * @return mixed
     */
    private function extractPlaceholdersKeys($string): mixed
    {
        // Regular expression to match content inside curly braces
        $pattern = '/\{([^}]*)}/';

        // Array to store the matches
        $matches = [];

        // Perform the regex match
        preg_match_all($pattern, $string, $matches);

        // The matches are in the second element of the result
        return $matches[1];
    }

    /**
     * @param mixed $template
     * @return array|string|string[]|null
     */
    public function getMaskedSmsTemplate(mixed $template): string|array|null
    {
        return preg_replace("/\{.*?}/", "(.*?)", $template);
    }
}

