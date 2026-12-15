<?php
namespace App\DTO;

class CreatePatientCaseDTO
{
    public string $issueDate = "";
    public string $name = "";
    public string $notes = "";

    public string $patientId = "";
    /** @var string[] */
    public array $patientAttachmentIds = [];

    public function toArray(): array
    {
        $payload = [
            'issue_date' => $this->issueDate,
            'name' => $this->name,
            'patient_id' => $this->patientId
        ];

        if ($this->notes !== '') {
            $payload['notes'] = $this->notes;
        }
        if ($this->patientAttachmentIds !== []) {
            $payload['patient_attachment_ids'] = array_values($this->patientAttachmentIds);
        }

        return $payload;
    }
}
