<?php
$rowByCarer=($_GET['rows']??'clients')==='carers';
$matrixPatients = [];
$matrixServices = [];
foreach ($servicesByDate as $date => $services) {
    foreach ($services as $service) {
        $rowId=$rowByCarer?(int)$service['carer_id']:$service['patient_id']; // 0: "Sem cuidadora" row
        $matrixPatients[$rowId]=$rowByCarer?$service['carer_name']:$service['patient_name'];
        if($rowByCarer)$service['_display_person']=$service['patient_name'];
        $matrixServices[$rowId][$date][]=$service;
    }
}
// Active clients with no carer on a day (today onwards) get a "Cuidadora não agendada" alert.
// Only without carer/status/search filters, where an empty cell really means nobody is booked.
$unscheduledPatients = [];
if (!$rowByCarer && !$selectedStatus && !$search) {
    foreach ($patients as $patient) {
        if (!patient_is_active($patient['status'] ?? '')) continue;
        if (!$selectedCarer) $unscheduledPatients[(int)$patient['id']] = true;
        if ((!$selectedPatient || $selectedPatient === (int)$patient['id']) && ($selectedMunicipality === 'all' || ($selectedMunicipality === '__unassigned' ? empty($patient['municipality']) : ($patient['municipality'] ?? '') === $selectedMunicipality))) $matrixPatients[$patient['id']] = $patient['name'];
    }
}
if($rowByCarer && !$selectedStatus && !$search)foreach($carers as $carer)if(carer_is_active($carer) && (!$selectedCarer || $selectedCarer===(int)$carer['id']))$matrixPatients[$carer['id']]=$carer['name'];
asort($matrixPatients, SORT_NATURAL | SORT_FLAG_CASE);
if(isset($matrixPatients[0]))$matrixPatients=[0=>$matrixPatients[0]]+$matrixPatients; // "Sem cuidadora" row first
