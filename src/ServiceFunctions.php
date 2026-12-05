<?php
require_once $_SERVER["DOCUMENT_ROOT"] . '/vendor/autoload.php';
use avadim\FastExcelReader\Excel;

class ServiceFunctions {

    /**
     * Loads the IVO data from an Excel file.
     * Returns an associative 2-dimensional array. The first dimension is the patient reference, and the second dimension is the field name.
     *
     * @param string $dataFilePath
     * @return string[][]|array[]
     */
    static public function loadIVOData($dataFilePath, $bloodSamplesFilePath) {
        try {
            $excel = Excel::open($dataFilePath);
        } catch (Exception $e) {
            throw new ServiceException("Error opening file: $dataFilePath: " . $e->getMessage());
        }

        $filename = basename($dataFilePath);
        $excel->dateFormatter('Y-m-d');
        $sheet = $excel->sheet("Table");
        if (!$sheet) {
            unset($excel);
            throw new ServiceException("Sheet 'Table' not found in file: $filename");
        }

        $IVOPatientsData = [];
        $bloodData = [];

        $principalDataTaskCodes = ['ELEGIBILITY', 'BASAL_ASSESS', 'LUNG_CANCER', 'LDCT'];
        try {
            $expected_header = ['subject_id', 'centro', 'origen_sujeto', 'fecha_consentimiento', 'elegible', 'fecha_nacimiento', 'edad', 'sexo',
                    'genero', 'fumador_estado', 'paquetes_anyo', 'edad_inicio_tabaco', 'edad_cese_tabaco', 'años_desde_cese', 'exposicion_laboral',
                    'familiar_1grado_cp', 'epoc', 'asma', 'Antecedentes de Apneas Obstructivas del sueño', 'cardiovascular', 'diabetes',
                    'renal_cronica', 'enfermedad_autoinmune', 'infeccion_reciente', 'corticoides_inmuno', 'peso', 'talla', 'imc', 'tos', 'hemoptisis',
                    'disnea', 'perdida_peso', 'fecha_idct', 'resultado_idct', 'num_nodulos', 'tam_nodulo_mm', 'tipo_nodulo', 'clasificacion_ldct',
                    'recomendacion', 'VDT', 'dx_final', 'fecha_dx', 'histologia', 'estadio', 'momento_muestra'];
            $IVOPatientsData = self::loadExcelData($sheet, $expected_header, $principalDataTaskCodes);
        } catch (Exception $e) {
            throw $e;
        } finally {
            unset($sheet);
            unset($excel);
        }

        # Now load the blood samples data from the "BloodSamples" sheet
        try {
            $excel = Excel::open($bloodSamplesFilePath);
        } catch (Exception $e) {
            throw new ServiceException("Error opening file: $bloodSamplesFilePath: " . $e->getMessage());
        }

        $filename = basename($bloodSamplesFilePath);
        $excel->dateFormatter('Y-m-d');
        $sheet = $excel->sheet("Table");
        if (!$sheet) {
            unset($excel);
            throw new ServiceException("Sheet 'Table' not found in file: $filename");
        }

        $bloodDataTaskCodes = ['VENIPUNCTURE'];
        try {
            $expected_header = ['subject_id', 'fecha_extraccion', 'hora_extraccion', 'volumen_extraccion', 'momento_muestra', 'hora_procesado',
                    'total_viales_plasma', 'aliquot_id'];

            $bloodData = self::loadExcelData($sheet, $expected_header, $bloodDataTaskCodes);
        } catch (Exception $e) {
            throw $e;
        } finally {
            unset($sheet);
            unset($excel);
        }

        // Organize the information in eCRF format (by TASKS and FORMS)
        $personalData = self::loadPersonalData($IVOPatientsData);
        $patientsData = [];
        self::IVO_to_eCRF($IVOPatientsData, $patientsData, 'fecha_consentimiento', $principalDataTaskCodes);
        self::IVO_to_eCRF($bloodData, $patientsData, 'fecha_extraccion', $bloodDataTaskCodes);

        return [$personalData, $patientsData];
    }

    /**
     * Create or update the patient data in the eCRF.
     * If the patient does not exist, it will be created. If the patient exists, his personal data will be updated if necessary.
     *
     * @param string $patientRef
     * @param string[] $personalData
     * @param string[] $IVOData
     */
    static public function updatePatientData($patientRef, $personalData, $IVOData) {
        static $subscriptionId = null;

        $api = LinkcareSoapAPI::getInstance();
        if (!$subscriptionId) {
            // Find the subscription ID of the ONCOIVD program
            try {
                $subscription = $api->subscription_get($GLOBALS['PROJECT_CODE'], $GLOBALS['TEAM_CODE']);
            } catch (APIException $e) {
                throw new ServiceException(ErrorCodes::DATA_MISSING, "Unable to find subscription for project " . $GLOBALS['PROJECT_CODE'] . ", Team" .
                        $GLOBALS['TEAM_CODE'] . ". Please check the configuration of the service. Error: " . $e->getMessage());
            }
            $subscriptionId = $subscription->getId();
        }

        $patient = self::findPatient($patientRef);
        if (!$patient) {
            // The CASE doesn't exist in the eCRF. Create it
            $patient = self::createPatient($patientRef, $personalData);
        } else {
            self::updatePatientContact($patient, $personalData);
        }

        $admission = self::findAdmission($patient->getId());
        $enrollDate = DateHelper::datePart($personalData['ENROLL_DATE']);
        if (!$admission) {
            // The ADMISSION doesn't exist in the eCRF. Create it
            $admission = $api->admission_create($patient->getId(), $subscriptionId, $enrollDate);
        }

        // if ($$enrollDate != explode(' ', $admission->getEnrolDate())[0]) {
        // // Update the enrollment date of the admission if it is different
        // $admission->setEnrolDate($enrollDate);
        // $admission->save();
        // }
        foreach ($IVOData as $date => $tasksList) {
            foreach ($tasksList as $taskCode => $formsList) {
                self::createOrUpdateTaskFromIVOData($patientRef, $admission, $date, $taskCode, $formsList);
            }
        }
    }

    /**
     *
     * @param string $patientRef
     * @return APICase;
     */
    static private function findPatient($patientRef) {
        $api = LinkcareSoapAPI::getInstance();

        $patients = $api->case_search($patientRef);
        if (empty($patients)) {
            return null;
        }
        if (count($patients) > 1) {
            throw new ServiceException(ErrorCodes::AMBIGUOUS, "Multiple patients found with reference $patientRef. Please specify a unique patient.");
        }

        return $patients[0];
    }

    /**
     *
     * @param string $patientId
     * @throws APIException::
     * @return APIAdmission
     */
    static private function findAdmission($patientId) {
        $api = LinkcareSoapAPI::getInstance();

        $patientAdmissions = $api->case_admission_list($patientId);
        $admission = null;
        foreach ($patientAdmissions as $adm) {
            if ($adm->getSubscription()->getProgram()->getCode() != $GLOBALS['PROJECT_CODE']) {
                continue;
            }
            $admission = $adm;
            break;
        }

        if (!$admission) {
            return null;
        }

        return $admission;
    }

    static private function createPatient($patientRef, $personalData) {
        $api = LinkcareSoapAPI::getInstance();

        // Create a new patient in the eCRF

        $contactData = new APIContact();
        $contactData->setBirthdate($personalData['BIRTHDATE']);
        $contactData->setGender($personalData['GENDER']);
        $identifier = new APIIdentifier();
        $identifier->setId('PARTICIPANT_REF');
        $identifier->setTeamId($GLOBALS['TEAM_CODE']);
        $identifier->setValue($patientRef);
        $contactData->addIdentifier($identifier);
        $patient = $api->case_insert($contactData);
        if (!$patient) {
            throw new ServiceException(ErrorCodes::DATA_MISSING, "Unable to create patient with reference $patientRef");
        }

        return $patient;
    }

    /**
     * Check if there is any change in the personal data of the patient and update it if necessary
     *
     * @param APICase $patient
     * @param array $personalData
     */
    static private function updatePatientContact($patient, $personalData) {
        $api = LinkcareSoapAPI::getInstance();

        $birthdateChanged = ($patient->getBirthdate() != $personalData['BIRTHDATE']);
        $genderChanged = ($patient->getGender() != $personalData['GENDER']);
        if (!$birthdateChanged && !$genderChanged) {
            return;
        }

        // Create a new patient in the eCRF
        $contactData = new APIContact();
        $contactData->setBirthdate($personalData['BIRTHDATE']);
        $contactData->setGender($personalData['GENDER']);

        $api->case_set_contact($patient->getId(), $contactData);
    }

    /**
     *
     * @param APIForm $form
     * @param string $itemCode
     * @param string $questionType
     * @param string $IVOField
     * @param string[] $IVOData
     * @param string $arrayRef
     * @param int $row
     * @return APIQuestion
     */
    static private function assignIVOValueToForm($form, $itemCode, $questionType, $value, $arrayRef = null, $row = null) {
        if ($arrayRef) {
            // It is a question in a row of an ARRAY
            if (APIQuestionTypes::isMultiOptions($questionType)) {
                $question = self::updateArrayOptionQuestionValue($form, $arrayRef, $row, $itemCode, $value, null, true, $questionType);
            } else {
                if (APIQuestionTypes::isSingleOption($questionType)) {
                    $question = self::updateArrayOptionQuestionValue($form, $arrayRef, $row, $itemCode, null, $value, true, $questionType);
                } elseif (APIQuestionTypes::isScalar($questionType)) {
                    $question = self::updateArrayTextQuestionValue($form, $arrayRef, $row, $itemCode, $value, true, $questionType);
                }
            }
        } else {
            if (APIQuestionTypes::isMultiOptions($questionType)) {
                $question = self::updateOptionQuestionValue($form, $itemCode, $value, null, true, $questionType);
            } else {
                if (APIQuestionTypes::isSingleOption($questionType)) {
                    $question = self::updateOptionQuestionValue($form, $itemCode, '?', $value, true, $questionType);
                } elseif (APIQuestionTypes::isScalar($questionType)) {
                    $question = self::updateTextQuestionValue($form, $itemCode, $value, true, $questionType);
                }
            }
        }

        return $question;
    }

    /**
     * Returns the list of selected options in a IVO check box field.
     * Check boxes in IVO are stored as a list of separate variables, where each variable represents one of the available
     * options, and the value is 0/1 to indicate whether the option is selected or not.
     *
     * @param string $IVOField
     * @param string[] $IVOData
     */
    static public function collectSelectedOptions($IVOField, $IVOData) {
        $selectedOptionIds = [];
        $optionId = 1;
        while (array_key_exists($IVOField . "___$optionId", $IVOData)) {
            if ($IVOData[$IVOField . "___$optionId"] == 1) {
                $selectedOptionIds[] = $optionId;
            }
            $optionId++;
        }

        return $selectedOptionIds;
    }

    /**
     * Sets the value of a Question in a FORM.
     * Returns the question of the Form that has been modified, or null if it was not found
     *
     * @param APIForm $form Form containing the question to be modified
     * @param string $itemCode ITEM CODE of the question that must be modified
     * @param string $value Value to assign to the question
     * @param bool $create If true, the question will be created if it does not exist (maybe it is a conditioned question that currently doesn't
     *        appear in the summary of the form)
     * @param string $questionType Type of the question to be modified (optional. Only necessary if the question is going to be created)
     * @return APIQuestion
     */
    static private function updateTextQuestionValue($form, $itemCode, $value, $create = false, $questionType = null) {
        if ($q = $form->findQuestion($itemCode)) {
            $q->setAnswer($value);
        } elseif ($create) {
            $q = new APIQuestion($itemCode, $value, null, $questionType);
        } else {
            throw new ServiceException(ErrorCodes::DATA_MISSING, "Error updating form " . $form->getFormCode() . ". Item '$itemCode' not found");
        }
        return $q;
    }

    /**
     * Sets the value of a Question that belongs to an ARRAY item in a FORM.
     * Returns the question of the Form that has been modified, or null if it was not found
     *
     * @param APIForm $form Form containing the question to be modified
     * @param string $arrayRef Reference of the array containing the question to be modified
     * @param int $row Row of the array containing the question to be modified
     * @param string $itemCode ITEM CODE of the question that must be modified
     * @param string $value Value to assign to the question
     * @param bool $create If true, the question will be created if it does not exist (maybe it is a conditioned question that currently doesn't
     *        appear in the summary of the form)
     * @param string $questionType Type of the question to be modified (optional. Only necessary if the question is going to be created)
     * @return APIQuestion
     */
    static private function updateArrayTextQuestionValue($form, $arrayRef, $row, $itemCode, $value, $create = true, $questionType = null) {
        if ($q = $form->findArrayQuestion($arrayRef, $row, $itemCode, $create, $questionType)) {
            $q->setAnswer($value);
        } else {
            throw new ServiceException(ErrorCodes::DATA_MISSING, "Error updating form " . $form->getFormCode() . ". Item '$itemCode' not found");
        }
        return $q;
    }

    /**
     * Sets the value of a multi-options Question (checkbox, radios) in a FORM.
     * Returns the question of the Form that has been modified, or null if it was not found
     *
     * @param APIForm $form Form containing the question to be modified
     * @param string $itemCode ITEM CODE of the question that must be modified
     * @param string|string[] $optionId Id/s of the options assigned as the answer to the question
     * @param string|string[] $optionValues Value/s of the options assigned as the answer to the question
     * @param bool $create If true, the question will be created if it does not exist (maybe it is a conditioned question that currently doesn't
     *        appear in the summary of the form)
     * @param string $questionType Type of the question to be modified (optional. Only necessary if the question is going to be created)
     * @return APIQuestion
     */
    static private function updateOptionQuestionValue($form, $itemCode, $optionId, $optionValues = null, $create = false, $questionType = null) {
        $ids = is_array($optionId) ? implode('|', $optionId) : $optionId;
        $values = is_array($optionValues) ? implode('|', $optionValues) : $optionValues;

        if ($q = $form->findQuestion($itemCode)) {
            $q->setOptionAnswer($ids, $values);
        } elseif ($create) {
            $q = new APIQuestion($itemCode, $values, $ids, $questionType);
        } else {
            throw new ServiceException(ErrorCodes::DATA_MISSING, "Error updating form " . $form->getFormCode() . ". Item '$itemCode' not found");
        }
        return $q;
    }

    /**
     * Sets the value of a multi-options Question (checkbox, radios) that belongs to an ARRAY item in a FORM.
     * Returns the question of the Form that has been modified, or null if it was not found
     *
     * @param APIForm $form Form containing the question to be modified
     * @param string $arrayRef Reference of the array containing the question to be modified
     * @param int $row Row of the array containing the question to be modified
     * @param string $itemCode ITEM CODE of the question that must be modified
     * @param string|string[] $optionId Id/s of the options assigned as the answer to the question
     * @param string|string[] $optionValues Value/s of the options assigned as the answer to the question
     * @param bool $create If true, the question will be created if it does not exist (maybe it is a conditioned question that currently doesn't
     *        appear in the summary of the form)
     * @param string $questionType Type of the question to be modified (optional. Only necessary if the question is going to be created)
     * @return APIQuestion
     */
    static private function updateArrayOptionQuestionValue($form, $arrayRef, $row, $itemCode, $optionId, $optionValues = null, $create = true,
            $questionType = null) {
        $ids = is_array($optionId) ? implode('|', $optionId) : $optionId;
        $values = is_array($optionValues) ? implode('|', $optionValues) : $optionValues;

        if ($q = $form->findArrayQuestion($arrayRef, $row, $itemCode, $create, $questionType)) {
            $q->setOptionAnswer($ids, $values);
        } else {
            throw new ServiceException(ErrorCodes::DATA_MISSING, "Error updating form " . $form->getFormCode() . ". Item '$itemCode' not found");
        }
        return $q;
    }

    /**
     * Find the "BLOOD PROCESSING" TASK of a patient given his reference.
     * If it doesn't exist, then it will be created
     * Returns NULL if the FORM is up to date (the aliquots have already been registered)
     *
     * @throws ServiceException If the FORM of the patient cannot be found or if there is any error
     * @param string $patientRef
     * @param string $teamCode Code of the supscription owner team
     * @return [APICase, APIAdmission, APITask, APIForm]
     */
    static public function findFormFromPatientRef($patientRef, $teamCode) {
        $api = LinkcareSoapAPI::getInstance();

        // Step 1: Find patients of the program that have the specified blood sample ID
        $filter = ['identifier' => ['code' => 'PARTICIPANT_REF', 'value' => $patientRef, 'program' => $GLOBALS['PROJECT_CODE'], 'team' => $teamCode]];
        $patients = $api->case_search(json_encode($filter));

        if (empty($patients)) {
            throw new ServiceException(ErrorCodes::NOT_FOUND, "No patient found with reference $patientRef with an admission in the care plan " .
                    $GLOBALS['PROJECT_CODE']);
        } else if (count($patients) > 1) {
            $ids = array_map(function ($p) {
                /** @var APICase $p */
                return $p->getId();
            }, $patients);
            throw new ServiceException(ErrorCodes::UNEXPECTED_ERROR, "More than one CQS patient found with reference $patientRef: Patient IDs: " .
                    implode(',', $ids));
        }

        /** @var APICase $patient */
        $patient = $patients[0];
        // Step 2: Find the ADMISSION of the patient
        $admission = self::findAdmission($patient->getId());
        if (!$admission) {
            throw new ServiceException(ErrorCodes::NOT_FOUND, "No admission found for patient $patientRef");
        }

        // Step 3: Find the BLOOD PROCESSING task of the admission
        $filter = new TaskFilter();
        $taskCode = 'PROC_BLOOD_SAMPLE';
        $filter->setTaskCodes($taskCode);
        $filter->setAdmissionIds($admission->getId());
        $tasks = $patient->getTaskList(2, 0, $filter);
        if (empty($tasks)) {
            // The BLOOD PROCESSING task doesn't exist. Create it automatically
            $taskId = $api->task_insert_by_task_code($admission->getId(), $taskCode);
            $tasks = [$api->task_get($taskId)];
        }

        $bpForm = null;
        $bpTask = null;
        $numForms = 0;
        foreach ($tasks as $task) {
            foreach ($task->getForms() as $form) {
                if ($form->getFormCode() != 'BLOOD_PROCESSING') {
                    continue;
                }
                $numForms++;
                if ($form->isClosed()) {
                    /*
                     * The BLOOD PROCESSION FORM exists, but it is closed.
                     * This is not considered an error, but simply indicates that the aliquots are already registered there is no need to do it again.
                     */
                    continue;
                }
                $bpForm = $form;
                $bpTask = $task;
                break;
            }
        }
        if (!$bpForm && $numForms == 0) {
            throw new ServiceException(ErrorCodes::NOT_FOUND, "The 'BLOOD PROCESSING' FORM was not found for patient $patientRef");
        }

        return [$patient, $admission, $bpTask, $bpForm];
    }

    static private function encodeTaskInitialValues($arrValues) {
        $initialValues = [];
        foreach ($arrValues as $code => $value) {
            $param = new stdClass();
            $param->code = $code;
            $param->value = $value;
            $initialValues[] = $param;
        }
        return $initialValues;
    }

    /**
     * Loads the data from an Excel sheet.
     *
     * @param mixed $sheet
     * @param string[] $expected_header List of expected columns in the header of the sheet. If any of them is missing, an exception will be thrown
     */
    static private function loadExcelData($sheet, $expected_header, $permittedTaskCodes = null) {
        $rawPatientsData = [];
        $header = null;
        foreach ($sheet->nextRow([], Excel::KEYS_FIRST_ROW) as $rowNum => $rowData) {

            if ($header === null) {
                $header = array_keys($rowData);
                # Verify that the header column has the expected columns
                $missingCols = implode(', ', array_diff($expected_header, $header));
                if (!empty($missingCols)) {

                    throw new ServiceException(ErrorCodes::INVALID_DATA_FORMAT, 'The IVO Excel file is missing one or more expected columns: ' .
                            $missingCols);
                }
            }
            foreach ($rowData as $col => $value) {
                $properties = IVOMapping::getIVOFieldInfo($col, $permittedTaskCodes); // This will throw an exception if the column is not recognized)
                if (!$properties) {
                    continue; // Skip unrecognized columns
                }
                $rowData[$col] = self::normalizeIVOValue($col, $value, $properties, $rowNum);
            }

            $rawPatientsData[] = $rowData;
        }

        return $rawPatientsData;
    }

    static private function normalizeIVOValue($col, $value, $properties, $rowNum) {
        if ($properties['type'] == APIQuestionTypes::DATE) {
            try {
                $value = DateHelper::formatDate($value);
            } catch (Exception $e) {
                throw new ServiceException(ErrorCodes::INVALID_DATA_FORMAT, "Invalid date format in field '$col' in row $rowNum: " . $e->getMessage());
            }
        }
        if ($properties['type'] == APIQuestionTypes::BOOLEAN) {
            try {
                if (in_array(strtolower($value), ['yes', 'y', '1', 'true', 's', 'si', 'sí'])) {
                    $value = 1;
                } elseif (in_array(strtolower($value), ['no', 'n', '0', 'false'])) {
                    $value = 0;
                } elseif (trim($value) === '') {
                    $value = null;
                } else {
                    throw new Exception("Invalid boolean value: '$value'");
                }
            } catch (Exception $e) {
                throw new ServiceException(ErrorCodes::INVALID_DATA_FORMAT, "Invalid datetime format in field '$col' in row $rowNum: " .
                        $e->getMessage());
            }
        }
        if (array_key_exists('value_mapping', $properties)) {
            $valueMapping = $properties['value_mapping'];
            // Map the IVO value to the Linkcare value
            $IVOValue = isNullOrEmpty($value) ? '(empty)' : $value;
            $value = array_key_exists($IVOValue, $valueMapping) ? $valueMapping[$IVOValue] : $value;
        }

        return $value;
    }

    static private function loadPersonalData($IVOData) {
        $personalData = [];
        foreach ($IVOData as $rowData) {
            $subjectId = $rowData['subject_id'];
            $patientRef = self::generatePatientRef($subjectId);
            foreach (IVOMapping::getPersonalDataFields() as $itemCode => $fieldInfo) {
                $personalData[$patientRef][$itemCode] = $rowData[$fieldInfo['field']];
            }
        }
        return $personalData;
    }

    /**
     * Organizes the IVO data into the eCRF format, which is structured by patient reference, task date, task code, form code, and item code.
     *
     * @param string[] $IVOData
     * @param string[] $ecrfData
     * @param string $refDateField IVO Field that should be considered as the TASK date
     */
    static private function IVO_to_eCRF($IVOData, &$ecrfData, $refDateField = 'fecha_consentimiento', $permittedTaskCodes = null) {
        if ($ecrfData === null) {
            $ecrfData = [];
        }

        foreach ($IVOData as $rowData) {
            $subjectId = $rowData['subject_id'];
            $patientRef = self::generatePatientRef($subjectId);

            $refDate = $rowData[$refDateField];
            if (!$refDate) {
                throw new ServiceException(ErrorCodes::INVALID_DATA_FORMAT, "Missing reference date '$refDateField' for patient $patientRef");
            }

            // Each row of the IVO data corresponds to a patient, and it has multiple fields that correspond to different tasks and forms in the eCRF.
            // We need to organize the data accordingly.
            foreach ($rowData as $IVOfieldName => $value) {
                $itemProperties = IVOMapping::getIVOFieldInfo($IVOfieldName, $permittedTaskCodes);
                if (!$itemProperties) {
                    // This field is not mapped to any eCRF item. Skip it.
                    continue;
                }
                $taskCode = $itemProperties['taskCode'];
                $formCode = $itemProperties['formCode'];
                $itemCode = $itemProperties['itemCode'];
                if (!$taskCode) {
                    // This field is not mapped to any eCRF task. Skip it.
                    continue;
                }

                $arrayRef = $itemProperties['arrayRef'] ?? null;
                if ($arrayRef) {
                    $arrayItemProperties = IVOMapping::getItemInfo($taskCode, $formCode, $arrayRef);
                    if (!$arrayItemProperties) {
                        throw new ServiceException(ErrorCodes::INVALID_DATA_FORMAT, "Array item '$arrayRef' not found in task '$taskCode', form '$formCode'");
                    }
                    /*
                     * This field represents belongs to an array. Its value must be a comma separated list of values, where each value corresponds to
                     * a row in the array.
                     */
                    $arrayRows = $ecrfData[$patientRef][$refDate][$taskCode][$formCode][$arrayRef] ?? [];
                    foreach (explode(',', $value) as $ix => $rowItemValue) {
                        $rowItemProperties = $itemProperties;
                        $rowItemProperties['value'] = trim($rowItemValue);
                        $arrayRows[$ix][$itemCode] = $rowItemProperties;
                    }

                    $arrItemProperties = ['taskCode' => $taskCode, 'formCode' => $formCode, 'itemCode' => $arrayRef,
                            'type' => APIQuestionTypes::ARRAY, 'value' => $arrayRows];
                    $ecrfData[$patientRef][$refDate][$taskCode][$formCode][$arrayRef] = $arrItemProperties;
                } else {
                    $itemProperties['value'] = $value;
                    $ecrfData[$patientRef][$refDate][$taskCode][$formCode][$itemCode] = $itemProperties;
                }
            }
        }
    }

    /**
     *
     * @param APIAdmission $admission
     * @param string $taskDate
     * @param string $taskCode
     * @param string[] $formsList
     */
    static private function createOrUpdateTaskFromIVOData($patientRef, $admission, $taskDate, $taskCode, $formsList) {
        if (empty($formsList)) {
            return; // No data informed for this task
        }
        $containsData = false;
        foreach ($formsList as $formCode => $formData) {
            foreach ($formData as $itemCode => $itemProperties) {
                if (!isNullOrEmpty($itemProperties['value'])) {
                    $containsData = true;
                    break;
                }
            }
        }

        if (!$containsData) {
            return; // No data informed for this task
        }

        $api = LinkcareSoapAPI::getInstance();

        $taskFilter = new TaskFilter();
        $taskFilter->setTaskCodes($taskCode);
        $foundTasks = $admission->getTaskList(1, 0, $taskFilter);

        $task = null;
        foreach ($foundTasks as $t) {
            // Check whether the TASK exists and matches the date of the IVO data. If it does, we will update it. Otherwise, we will create a new TASK
            if (DateHelper::datePart($t->getDate()) == DateHelper::datePart($taskDate)) {
                $task = $t;
                break;
            }
        }

        if (!$task) {
            $taskId = $api->task_insert_by_task_code($admission->getId(), $taskCode, $taskDate);
            $task = $api->task_get($taskId);
        }

        foreach ($formsList as $formCode => $formData) {
            $taskForms = $task->findForm($formCode);
            if (empty($taskForms)) {
                $formId = $api->form_insert($task->getId(), $formCode, null);
                $form = $api->form_get_summary($formId);
            } else {
                $form = $taskForms[0];
            }

            $questionsArray = [];
            foreach ($formData as $itemCode => $itemProperties) {
                $questionType = $itemProperties['type'];
                $itemValue = $itemProperties['value'];

                if ($questionType == APIQuestionTypes::ARRAY) {
                    /*
                     * This field represents a whole array, and the value is a list of the rows in the array. Create as many rows as necessary
                     */
                    $row = 1;
                    foreach ($itemValue as $rowData) {
                        foreach ($rowData as $rowItemCode => $rowItemProperties) {
                            $rowQuestionType = $rowItemProperties['type'];
                            $rowItemValue = $rowItemProperties['value'];
                            $questionsArray[] = self::assignIVOValueToForm($form, $rowItemCode, $rowQuestionType, $rowItemValue, $itemCode, $row);
                        }
                        $row++;
                    }
                } else {
                    $questionsArray[] = self::assignIVOValueToForm($form, $itemCode, $questionType, $itemValue);
                }
            }

            if (!empty($questionsArray)) {
                $api->form_set_all_answers($form->getId(), $questionsArray, true);
                $task->setDate(null);
                $task->setDate($taskDate);
                $task->save();
            }

            // If the FORM is a VENIPUNCTURE form, register the aliquots in the Shipments database
            if ($formCode == 'BLOOD_SAMPLE') {
                $registered = [];
                // Remove the aliquots that are no longer present in the form
                $existingAliquots = ShipmentFunctions::loadAliquotsByTask($task->getId());
                foreach ($formData['ALIQUOTS_ARRAY']['value'] ?? [] as $aliquotData) {
                    $aliquotId = $aliquotData['ALIQUOT_ID']['value'] ?? null;
                    if (isNullOrEmpty($aliquotId)) {
                        continue;
                    }
                    $registered[] = $aliquotId;

                    $aliquot = new Aliquot();
                    $aliquot->id = $aliquotId;
                    $aliquot->patientRef = $patientRef;
                    $aliquot->patientId = $admission->getCase()->getId();
                    $aliquot->taskId = $task->getId();
                    $aliquot->type = 'PLASMA';
                    $aliquot->statusId = AliquotStatus::AVAILABLE;
                    $aliquot->locationId = $admission->getSubscription()->getTeam()->getId();
                    $aliquot->lastUpdate = $taskDate;
                    $aliquot->created = $taskDate;
                    $aliquot->save(AliquotAuditActions::CREATED);
                }

                foreach ($existingAliquots as $a) {
                    if (in_array($a->id, $registered)) {
                        continue; // The aliquot is still present in the form. No need to delete it
                    }
                    $a->delete();
                }

                Database::getInstance()->commit();
                Database::getInstance()->beginTransaction();
            }
        }
    }

    /**
     * Generates a patient reference from the subject ID.
     * The patient reference is a string that starts with "OSX" followed by the subject ID padded with zeros to 3 digits.
     *
     * @param string $subjectId
     * @return string
     */
    static private function generatePatientRef($subjectId) {
        return "OSX" . sprintf("%03d", $subjectId);
    }
}