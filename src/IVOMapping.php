<?php

class IVOMapping {

    /**
     *
     * @return string[]
     */
    static public function getTaskCodes() {
        return array_keys(self::getFieldMappings());
    }

    /**
     * Returns the FORM_CODES of the FORMS that can exist in a TASK
     *
     * @param string $taskCode
     * @return string[]
     */
    static public function getFormCodes($taskCode) {
        $mappings = self::getFieldMappings();
        return array_key_exists($taskCode, $mappings) ? array_keys($mappings[$taskCode]) : [];
    }

    static public function getItemInfo($taskCode, $formCode, $itemCode) {
        $mappings = self::getFieldMappings();
        if (array_key_exists($taskCode, $mappings) && array_key_exists($formCode, $mappings[$taskCode])) {
            return $mappings[$taskCode][$formCode][$itemCode] ?? null;
        }
    }

    /**
     * Returns an associative array with the following items:
     * 'field' => Name of the field in the file provided by IVO
     * 'taskCode' => the code of the TASK of the eCRF where the IVO field is stored
     * 'formCode' => the code of the form of the eCRF where the IVO field is stored
     * 'itemCode' => the code of the item of the eCRF where the IVO field is stored
     * 'type' => Type of the item in the eCRF (see APIQuestionTypes class)
     * 'arrayRef' => if the item is part of an array, the code of the array item in the eCRF
     * 'value_mapping' => if the item is a radio button, an associative array mapping the values of the IVO field to the values of the eCRF item
     *
     * @param string $IVOField
     * @param string[] $permittedTaskCodes optional array of task codes to filter the search
     * @param string[] $permittedFormCodes optional array of form codes to filter the search
     * @return string[]
     */
    static public function getIVOFieldInfo($IVOField, $permittedTaskCodes = null, $permittedFormCodes = null) {
        static $fieldList = null;

        if ($fieldList === null) {
            $fieldList = [];

            $personalDataFields = self::getPersonalDataFields();
            foreach ($personalDataFields as $fieldProperties) {
                $fieldList[] = $fieldProperties;
            }

            $IVOMapping = self::getFieldMappings();

            foreach ($IVOMapping as $taskForms) {
                foreach ($taskForms as $formMappings) {
                    foreach ($formMappings as $itemProperties) {
                        $fieldList[] = $itemProperties;
                    }
                }
            }
        }

        $matches = array_filter($fieldList,
                function ($field) use ($IVOField, $permittedTaskCodes, $permittedFormCodes) {
                    if ($field['taskCode'] !== null && $permittedTaskCodes !== null && !in_array($field['taskCode'], $permittedTaskCodes)) {
                        return false;
                    }
                    if ($field['formCode'] !== null && $permittedFormCodes !== null && !in_array($field['formCode'], $permittedFormCodes)) {
                        return false;
                    }
                    if (array_key_exists('field', $field) && $field['field'] === $IVOField) {
                        return true;
                    }
                    return false;
                });
        if (count($matches) > 0) {
            return array_values($matches)[0];
        }

        return null;
    }

    /**
     *
     * @param string $formCode
     * @return string[]
     */
    static public function getFormMappings($formCode) {
        $fieldMappings = self::getFieldMappings();

        foreach ($fieldMappings as $taskForms) {
            if (array_key_exists($formCode, $taskForms)) {
                return $taskForms[$formCode];
            }
        }

        return [];
    }

    static function getPersonalDataFields() {
        $fields["BIRTHDATE"] = ['field' => 'fecha_nacimiento', 'type' => APIQuestionTypes::DATE];
        $fields["GENDER"] = ['field' => 'sexo', 'type' => APIQuestionTypes::VERTICAL_RADIO, "value_mapping" => ["Hombre" => "M", "Mujer" => "F"]];
        $fields["ENROLL_DATE"] = ['taskCode' => 'ELEGIBILITY', 'formCode' => 'ELEGIBILITY', 'itemCode' => 'IC_DATE',
                'field' => 'fecha_consentimiento', 'type' => APIQuestionTypes::DATE];

        foreach ($fields as $key => $fieldInfo) {
            if (!array_key_exists('taskCode', $fieldInfo)) {
                $fieldInfo['taskCode'] = null;
            }
            if (!array_key_exists('formCode', $fieldInfo)) {
                $fieldInfo['formCode'] = null;
            }
            if (!array_key_exists('itemCode', $fieldInfo)) {
                $fieldInfo['itemCode'] = null;
            }
            $fields[$key] = $fieldInfo;
        }

        return $fields;
    }

    static private function getFieldMappings() {
        $IVOMapping = [];

        $taskCode = 'ELEGIBILITY';
        $IVOMapping[$taskCode]['ELEGIBILITY']['CENTER'] = ['field' => 'centro', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["IVO" => "IVO"]];
        $IVOMapping[$taskCode]['ELEGIBILITY']['SUBJECT_ORIGIN'] = ['field' => 'origen_sujeto', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["I-ELCAP" => "I-ELCAP", "Otros" => "OTHER", "CP diagnostico" => "LC_DIAGNOSED", "CP sospecha" => "LC_SUSPECTED"]];
        $IVOMapping[$taskCode]['ELEGIBILITY']['ELEGIBLE'] = ['field' => 'elegible', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['ELEGIBILITY']['IC_DATE'] = ['field' => 'fecha_consentimiento', 'type' => APIQuestionTypes::DATE];

        $taskCode = 'BASAL_ASSESS';
        $IVOMapping[$taskCode]['RISKS_SMOKING']['SMOKER_STATUS'] = ['field' => 'fumador_estado', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["Actual" => "SMOKER", "Exfumador" => "EX-SMOKER", "Nunca" => "NEVER"]];
        $IVOMapping[$taskCode]['RISKS_SMOKING']['PACKS_YEAR'] = ['field' => 'paquetes_anyo', 'type' => APIQuestionTypes::NUMERICAL];
        $IVOMapping[$taskCode]['RISKS_SMOKING']['START_AGE'] = ['field' => 'edad_inicio_tabaco', 'type' => APIQuestionTypes::NUMERICAL];
        $IVOMapping[$taskCode]['RISKS_SMOKING']['END_AGE'] = ['field' => 'edad_cese_tabaco', 'type' => APIQuestionTypes::NUMERICAL];
        $IVOMapping[$taskCode]['RISKS_SMOKING']['YEARS_SINCE_QUIT'] = ['field' => 'años_desde_cese', 'type' => APIQuestionTypes::NUMERICAL];
        $IVOMapping[$taskCode]['RISKS_SMOKING']['OCUPATIONAL_EXPOSURE'] = ['field' => 'exposicion_laboral',
                'type' => APIQuestionTypes::VERTICAL_RADIO, "value_mapping" => ["No" => "0", "Sí" => "1", "(empty)" => "99"]];
        $IVOMapping[$taskCode]['RISKS_SMOKING']['FIRST_GRADE_LC'] = ['field' => 'familiar_1grado_cp', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["No" => "0", "Sí" => "1", "(empty)" => "99"]];

        $IVOMapping[$taskCode]['COMORBIDITES']['COPD'] = ['field' => 'epoc', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['COMORBIDITES']['ASTHMA'] = ['field' => 'asma', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['COMORBIDITES']['APNEA'] = ['field' => 'Antecedentes de Apneas Obstructivas del sueño',
                'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['COMORBIDITES']['CARDIOVASCULAR'] = ['field' => 'cardiovascular', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['COMORBIDITES']['DIABETES'] = ['field' => 'diabetes', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['COMORBIDITES']['CKD'] = ['field' => 'renal_cronica', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['COMORBIDITES']['RECENT_INFECTIOUS'] = ['field' => 'infeccion_reciente', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['COMORBIDITES']['CORTICO_IMMUNO'] = ['field' => 'corticoides_inmuno', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['COMORBIDITES']['AUTOIMMUNE_DISEASE'] = ['field' => 'enfermedad_autoinmune', 'type' => APIQuestionTypes::BOOLEAN];

        $IVOMapping[$taskCode]['CLINICAL_BASAL']['WEIGHT'] = ['field' => 'peso', 'type' => APIQuestionTypes::NUMERICAL];
        $IVOMapping[$taskCode]['CLINICAL_BASAL']['HEIGHT'] = ['field' => 'talla', 'type' => APIQuestionTypes::NUMERICAL];
        $IVOMapping[$taskCode]['CLINICAL_BASAL']['COUGH'] = ['field' => 'tos', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['CLINICAL_BASAL']['HEMOPTYSIS'] = ['field' => 'hemoptisis', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['CLINICAL_BASAL']['DYSPNOEA'] = ['field' => 'disnea', 'type' => APIQuestionTypes::BOOLEAN];
        $IVOMapping[$taskCode]['CLINICAL_BASAL']['WEIGHT_LOSS'] = ['field' => 'perdida_peso', 'type' => APIQuestionTypes::BOOLEAN];

        $taskCode = 'LUNG_CANCER';
        $IVOMapping[$taskCode]['LUNG_CANCER']['HISTOLOGY'] = ['field' => 'histologia', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["Adeno" => "ADENO", "Escamoso" => "SQUAMOUS", "SCLC" => "SCLC", "Otro" => "OTHER",
                        "No aplica" => "NOT_APPLICABLE"]];
        $IVOMapping[$taskCode]['LUNG_CANCER']['STAGE'] = ['field' => 'estadio', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["I" => "I", "II" => "II", "III" => "III", "IV" => "IV", "No aplica" => "NOT_APPLICABLE"]];
        $IVOMapping[$taskCode]['LUNG_CANCER']['SAMPLE_TIME'] = ['field' => 'momento_muestra', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["Pre" => "PRE", "Durante" => "DURING", "Post" => "POST", "No aplica" => "NOT_APPLICABLE"]];

        $taskCode = 'LDCT';
        $IVOMapping[$taskCode]['LDCT']['LDCT_DATE'] = ['field' => 'fecha_idct', 'type' => APIQuestionTypes::DATE];
        $IVOMapping[$taskCode]['LDCT']['LDCT_RESULT'] = ['field' => 'resultado_idct', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["Negativo" => "0", "Indeterminado" => "99", "Positivo" => "1"]];
        $IVOMapping[$taskCode]['LDCT']['NODULES_NUM'] = ['field' => 'num_nodulos', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["0" => "0", "1" => "1", "2-4" => "2-4", ">4" => ">4"]];
        $IVOMapping[$taskCode]['LDCT']['NODULES_SIZE'] = ['field' => 'tam_nodulo_mm', 'type' => APIQuestionTypes::NUMERICAL];
        $IVOMapping[$taskCode]['LDCT']['NODULES_TYPE'] = ['field' => 'tipo_nodulo', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["Sólido" => "SOLID", "Subsólido" => "SUBSOLID", "GGO" => "GGO", "No aplica" => "NOT_APPLICABLE"]];
        $IVOMapping[$taskCode]['LDCT']['LDCT_CLASSIFICATION'] = ['field' => 'clasificacion_ldct', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["Lung-rads" => "LUNG-RADS", "Nelson" => "NELSON", "Otro" => "OTHER", "No aplica" => "NOT_APPLICABLE"]];
        $IVOMapping[$taskCode]['LDCT']['RECOMENDATION'] = ['field' => 'recomendacion', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["PET" => "PET", "Seguimiento" => "FOLLOW-UP", "Derivación" => "REFERRAL"]];
        $IVOMapping[$taskCode]['LDCT']['VDT'] = ['field' => 'VDT', 'type' => APIQuestionTypes::NUMERICAL];

        $taskCode = 'FINAL_DIAG';
        $IVOMapping[$taskCode]['FINAL_DIAG']['DX_FINAL'] = ['field' => 'dx_final', 'type' => APIQuestionTypes::VERTICAL_RADIO,
                "value_mapping" => ["Benigno" => "BENIGN", "Cáncer pulmón" => "CANCER", "Otro" => "OTHER", "Indeterminado" => "UNDET"]];
        $IVOMapping[$taskCode]['FINAL_DIAG']['DX_DATE'] = ['field' => 'fecha_dx', 'type' => APIQuestionTypes::DATE];

        $taskCode = 'VENIPUNCTURE';
        $IVOMapping[$taskCode]['BLOOD_SAMPLE']['EXTRACTION_DATE'] = ['field' => 'fecha_extraccion', 'type' => APIQuestionTypes::DATE];
        $IVOMapping[$taskCode]['BLOOD_SAMPLE']['EXTRACTION_TIME'] = ['field' => 'hora_extraccion', 'type' => APIQuestionTypes::TIME];
        $IVOMapping[$taskCode]['BLOOD_SAMPLE']['EXTRACTION_VOLUME'] = ['field' => 'volumen_extraccion', 'type' => APIQuestionTypes::NUMERICAL];
        $IVOMapping[$taskCode]['BLOOD_SAMPLE']['SAMPLE_TIME'] = ['field' => 'momento_muestra', 'type' => APIQuestionTypes::VERTICAL_RADIO];
        $IVOMapping[$taskCode]['BLOOD_SAMPLE']['PROCESSING_TIME'] = ['field' => 'hora_procesado', 'type' => APIQuestionTypes::TIME];
        $IVOMapping[$taskCode]['BLOOD_SAMPLE']['TOTAL_VIALS'] = ['field' => 'total_viales_plasma', 'type' => APIQuestionTypes::NUMERICAL];
        $IVOMapping[$taskCode]['BLOOD_SAMPLE']['EXTRACTION_ID'] = ['field' => 'extraction_id', 'type' => APIQuestionTypes::TEXT];
        $IVOMapping[$taskCode]['BLOOD_SAMPLE']['ALIQUOTS_ARRAY'] = ['field' => '', 'type' => APIQuestionTypes::ARRAY];
        $IVOMapping[$taskCode]['BLOOD_SAMPLE']['ALIQUOT_ID'] = ['field' => 'aliquot_id', 'type' => APIQuestionTypes::TEXT,
                'arrayRef' => 'ALIQUOTS_ARRAY'];

        // Include taskCode, formCode and itemCode in the fieldProperties for easier access
        foreach ($IVOMapping as $taskCode => $taskForms) {
            foreach ($taskForms as $formCode => $formMappings) {
                foreach ($formMappings as $itemCode => $fieldProperties) {
                    $fieldProperties['taskCode'] = $taskCode;
                    $fieldProperties['formCode'] = $formCode;
                    $fieldProperties['itemCode'] = $itemCode;
                    $IVOMapping[$taskCode][$formCode][$itemCode] = $fieldProperties;
                }
            }
        }

        return $IVOMapping;
    }
}
