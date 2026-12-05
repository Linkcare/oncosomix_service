<?php
// Service functions invoked from the Linkcare Platform's background daemon
error_reporting(E_ERROR); // Do not report warnings to avoid undesired characters in output stream

require_once $_SERVER["DOCUMENT_ROOT"] . '/vendor/autoload.php';
use avadim\FastExcelReader\Excel;

// Deactivate CORS for debug
$GLOBALS['DISABLE_CORS'] = true;
if ($GLOBALS['DISABLE_CORS']) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: X-API-token, Content-Type');
    header('Access-Control-Allow-Methods: POST, OPTIONS');

    // If it is a preflight request, respond with 204 No Content
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit();
    }
}

// Link the config params
require_once ("src/default_conf.php");

setSystemTimeZone();
error_reporting(0);

if ($_SERVER['REQUEST_METHOD'] != 'POST') {
    return;
}

// Response is always returned as JSON
header('Content-type: application/json');

$function = $_GET['function'];
$logger = ServiceLogger::init($GLOBALS['LOG_LEVEL'], $GLOBALS['LOG_DIR']);

$publicFunctions = ['import_IVO'];

if (in_array($function, $publicFunctions)) {
    $json = file_get_contents('php://input');
    try {
        $parameters = json_decode($json);
        if (trim($json) != '' && $parameters == null) {
            throw new Exception("Invalid parameters");
        }

        // The public rest function invoked from the Linkcare Platform's PROGRAM must be executed in a service session
        $apiSession = initServiceSession();

        Database::init($GLOBALS['ALIQUOTS_DB_URI'], $logger);
        Database::getInstance()->beginTransaction(); // Execute all commands in transactional mode
        ShipmentFunctions::setTimezone($apiSession->getTimezone());

        $serviceResponse = $function($parameters);

        Database::getInstance()->commit();
    } catch (ServiceException $e) {
        if (Database::getInstance()) {
            Database::getInstance()->rollback();
        }
        $logger->error("Service Exception: " . $e->getErrorMessage());
        $serviceResponse = new BackgroundServiceResponse(BackgroundServiceResponse::ERROR, $e->getErrorMessage());
    } catch (Exception $e) {
        if (Database::getInstance()) {
            Database::getInstance()->rollback();
        }
        $logger->error("General exception: " . $e->getMessage());
        $serviceResponse = new BackgroundServiceResponse(BackgroundServiceResponse::ERROR, $e->getMessage());
    } catch (Error $e) {
        if (Database::getInstance()) {
            Database::getInstance()->rollback();
        }
        $logger->error("Execution error: " . $e->getMessage());
        $serviceResponse = new BackgroundServiceResponse(BackgroundServiceResponse::ERROR, $e->getMessage());
    } finally {
        WSAPI::apiDisconnect();
    }
} else {
    $serviceResponse = new BackgroundServiceResponse(BackgroundServiceResponse::ERROR, "Function $function not implemented");
}

echo $serviceResponse->toString();
return;

/**
 * Initializes an API session for the Service User configured in the system.
 *
 * @return APISession
 */
function initServiceSession() {
    /* All the operations will be performed by a "service" user */
    $api = WSAPI::apiConnect($GLOBALS["WS_LINK"], null, $GLOBALS["SERVICE_USER"], $GLOBALS["SERVICE_PASSWORD"], null, null, false,
            $GLOBALS["DEFAULT_LANGUAGE"], $GLOBALS["DEFAULT_TIMEZONE"]);
    return $api->getSession();
}

/* ****************************************************************** */
/* ********************* PUBLIC REST FUNCTIONS ********************** */
/* ****************************************************************** */

/**
 * Imports the data exported from the IVO platform updates the patients information in the eCRF.
 * If the patient doesn't exist, then a new ADMISSION is created
 *
 * @param stdClass $parameters
 * @return BackgroundServiceResponse
 */
function import_IVO($parameters) {
    $serviceResponse = new BackgroundServiceResponse(BackgroundServiceResponse::IDLE, "");

    $IVOFiles = glob(__DIR__ . '/IVO_data/*.xlsx');
    if (empty($IVOFiles)) {
        return new BackgroundServiceResponse(BackgroundServiceResponse::IDLE, "No IVO data files (*.xlsx) pending to import.");
    }

    $IVOFilesPrincipal = [];
    $IVOFilesSangre = [];

    foreach ($IVOFiles as $file) {
        /*
         * There are 2 types of files: one contains the information of the patients, and the other contains the information of the blood samples.
         * The files are named with the pattern: Oncosomix Exportaciones Principal_YYYYMMDD.xlsx and Oncosomix Exportaciones Sangre_YYYYMMDD.xlsx.
         */
        $matches = [];
        if (preg_match('~Oncosomix Exportaciones\s(\w+)\s(\d{6})\.xlsx~', basename($file), $matches)) {
            $fileType = $matches[1];
            $fileDate = $matches[2];
            if ($fileType == 'Principal') {
                $IVOFilesPrincipal[$fileDate] = $file;
            } elseif ($fileType == 'Sangre') {
                $IVOFilesSangre[$fileDate] = $file;
            }
        }
    }

    if (empty($IVOFilesPrincipal)) {
        return new BackgroundServiceResponse(BackgroundServiceResponse::IDLE, "No IVO data files (*.xlsx) pending to import.");
    }

    $filePath = reset($IVOFilesPrincipal); // Get the first file found;
    $fileDate = key($IVOFilesPrincipal);

    $bloodSamplesFile = array_key_exists($fileDate, $IVOFilesSangre) ? $IVOFilesSangre[$fileDate] : null;
    if (!$bloodSamplesFile) {
        return new BackgroundServiceResponse(BackgroundServiceResponse::IDLE, "Blood samples file associated to $filePath not found. Cannot process IVO data.");
    }

    $processFile = $filePath . '.processing';
    if (file_exists($processFile) && !unlink($processFile)) {
        return new BackgroundServiceResponse(BackgroundServiceResponse::IDLE, "Error deleting previous file: $processFile. Verify the the directory is writable.");
    }

    if (!rename($filePath, $processFile)) {
        return new BackgroundServiceResponse(BackgroundServiceResponse::IDLE, "Error renaming $filePath to $processFile. Verify the the directory is writable.");
    }

    list($personalData, $IVOData) = ServiceFunctions::loadIVOData($processFile, $bloodSamplesFile);
    foreach ($IVOData as $patientRef => $patientData) {
        try {
            ServiceFunctions::updatePatientData($patientRef, $personalData[$patientRef], $patientData);
        } catch (Exception $e) {
            $serviceResponse->setCode(BackgroundServiceResponse::ERROR);
            $errorMsg = "Error importing IVO data for patient $patientRef: " . $e->getMessage();
            $serviceResponse->setMessage($errorMsg);
            $serviceResponse->addDetails("Patient $patientRef: ERROR");
            ServiceLogger::getInstance()->error($errorMsg);
            return $serviceResponse;
        }

        $msg = "Patient $patientRef: IVO data imported successfully.";
        ServiceLogger::getInstance()->info($msg, 1);
        echo " "; // Send space to the output buffer to avoid timeouts, because the processing of all patients can take a long time
        flush();
    }

    $msg = "IVO data imported successfully. Total patients processed: " . count($IVOData);
    $serviceResponse->setCode(BackgroundServiceResponse::SUCCESS);
    $serviceResponse->addDetails($msg);

    unlink($processFile); // Remove the processing file after processing
    unlink($bloodSamplesFile); // Remove the blood samples file after processing

    return $serviceResponse;
}

/* ******* Internal funcions ************************************************** */
/**
 * Loads the data provided by IVO (Excel file) about the patients recruited.
 * The returned value is a multi dimensional array indexed by patient reference.
 *
 * @param string $dataFile
 * @param string $teamCode Code of the team owner of the Subscription
 * @return array Associative array with the IDs of the aliquots indexed by patient reference / aliquot type
 */
function loadIVOData($dataFile, $teamCode) {
    try {
        $excel = Excel::open($dataFile);
    } catch (Exception $e) {
        throw new ServiceException("Error opening file: $dataFile: " . $e->getMessage());
    }

    $filename = basename($dataFile);
    $excel->dateFormatter('Y-m-d');
    $sheet = $excel->sheet("Datos");
    if (!$sheet) {
        throw new ServiceException("Sheet 'Datos' not found in file: $filename");
    }

    // OR
    $patientSamples = [];
    foreach ($sheet->nextRow([], Excel::KEYS_FIRST_ROW) as $rowNum => $rowData) {
        // sample_id order_id sample_type collection_date plate position plate_location plate_collection plate_delivery patient_id volume haemolysis
        // plate_type key
        $bloodSampleId = $rowData['order_id'];

        $sampleType = $rowData['sample_type'];
        if (trim($sampleType) == '') {
            throw new ServiceException("Sample type not informed for blood sample $bloodSampleId in file $filename, row: $rowNum");
        }

        $aliquotId = $rowData['sample_id'];
        if (trim($aliquotId) == '') {
            throw new ServiceException("Unknown sample type: " . $rowData['sample_type'] . "in file $filename, row: $rowNum");
        }

        switch (strtolower($sampleType)) {
            case 'sangre total' :
                $type = 'WHOLE_BLOOD';
                break;
            case 'plasma edta' :
                $type = 'PLASMA';
                break;
            case 'mononucleares' :
                $type = 'PBMC';
                break;
            case 'suero' :
                $type = 'SERUM';
                break;
            default :
                throw new ServiceException("Unknown sample type: " . $rowData['sample_type'] . "in file $filename, row: $rowNum");
        }
        if (array_key_exists($bloodSampleId, $patientSamples) && array_key_exists($type, $patientSamples[$bloodSampleId]['samples'])) {
            $patientSamples[$bloodSampleId]['samples'][$type][] = $aliquotId;
        } else {
            $patientSamples[$bloodSampleId]['samples'][$type] = [$aliquotId];
        }
    }

    // Find in the eCRF the patient and blood processing form that corresponds to each blood sample
    foreach (array_keys($patientSamples) as $bloodSampleId) {
        try {
            list($patient, $bpForm) = ServiceFunctions::findFormFromBloodSampleId($bloodSampleId);
            $patientSamples[$bloodSampleId]['patient'] = $patient;
            $patientSamples[$bloodSampleId]['form'] = $bpForm;
            $patientSamples[$bloodSampleId]['displayName'] = $bloodSampleId . ' (' . $patient->getNickname() . ')';
        } catch (Exception $e) {
            $patientSamples[$bloodSampleId]['displayName'] = $bloodSampleId . ' (unknown patient)';
            $patientSamples[$bloodSampleId]['error'] = $e->getMessage();
        }
    }

    return $patientSamples;
}
