<?php
/**
 * MedCare CRM - Appointments Page (PHP 5.6)
 * Used in Module 3 Change Request (MED-102): Follow-up scheduling & consultation fee summary.
 */

require_once dirname(__FILE__) . '/../includes/auth.php';
require_once dirname(__FILE__) . '/../config/db.php';
require_once dirname(__FILE__) . '/../includes/helpers.php';

require_login();
$tenant_id = current_tenant_id();
$notice    = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $_POST['action'] == 'schedule') {
    $patient_id  = (int)$_POST['patient_id'];
    $doctor_id   = (int)$_POST['doctor_id'];
    $appt_date   = db_escape($_POST['appointment_date']);
    $visit_type  = db_escape($_POST['visit_type']);
    $complaint   = db_escape(sanitize_input($_POST['chief_complaint']));
    $fee         = (float)$_POST['consultation_fee'];

    // MED-102: Verify the submitted patient_id and doctor_id belong to the logged-in tenant.
    $patient_ok = db_fetch_all(db_query(
        "SELECT id FROM patients WHERE id = $patient_id AND tenant_id = $tenant_id LIMIT 1"
    ));
    $doctor_ok = db_fetch_all(db_query(
        "SELECT id FROM users WHERE id = $doctor_id AND tenant_id = $tenant_id LIMIT 1"
    ));

    if (count($patient_ok) != 1 || count($doctor_ok) != 1) {
        $notice = 'Could not schedule appointment: patient or doctor not found for this clinic.';
    } else {
        $sql = "INSERT INTO appointments "
             . "(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) "
             . "VALUES ($tenant_id, $patient_id, $doctor_id, '$appt_date', '$visit_type', 'scheduled', '$complaint', $fee)";

        if (db_query($sql)) {
            $notice = 'Appointment scheduled.';
        } else {
            $notice = 'Could not schedule appointment.';
        }
    }
}

// MED-102: Summary bar - scheduled appointment count and projected consultation fees (current tenant only).
$summary_rows = db_fetch_all(db_query(
    "SELECT COUNT(*) AS total_scheduled, COALESCE(SUM(consultation_fee), 0) AS projected_fees "
    . "FROM appointments "
    . "WHERE tenant_id = $tenant_id AND status = 'scheduled'"
));
$summary = isset($summary_rows[0]) ? $summary_rows[0] : array('total_scheduled' => 0, 'projected_fees' => 0);

// MED-102: Quick filter for follow-up visits (only 'follow_up' is accepted).
$filter_visit_type = (isset($_GET['visit_type']) && $_GET['visit_type'] === 'follow_up') ? 'follow_up' : '';

$filter_status = isset($_GET['status']) ? db_escape($_GET['status']) : '';
$sql = "SELECT a.*, p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name "
     . "FROM appointments a "
     . "JOIN patients p ON p.id = a.patient_id "
     . "JOIN users u ON u.id = a.doctor_id "
     . "WHERE a.tenant_id = $tenant_id";

if ($filter_status != '') {
    $sql .= " AND a.status = '$filter_status'";
}
if ($filter_visit_type != '') {
    $sql .= " AND a.visit_type = '$filter_visit_type'";
}
$sql .= " ORDER BY a.appointment_date DESC";

$appointments = db_fetch_all(db_query($sql));
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Appointments - <?php echo APP_NAME; ?></title>
</head>
<body>
    <h1>Appointments (Clinic Tenant #<?php echo $tenant_id; ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="billing.php">Billing</a> | <a href="reports.php">Reports</a></p>

    <?php if ($notice != ''): ?>
        <p><strong><?php echo htmlspecialchars($notice); ?></strong></p>
    <?php endif; ?>

    <!-- MED-102: Summary bar -->
    <p>
        <strong>Scheduled appointments:</strong> <?php echo (int)$summary['total_scheduled']; ?>
        | <strong>Projected consultation fees:</strong> $<?php echo number_format((float)$summary['projected_fees'], 2); ?>
        | <strong>Filter:</strong>
        <?php if ($filter_visit_type == 'follow_up'): ?>
            <a href="appointments.php">All visit types</a> | Follow-ups only
        <?php else: ?>
            All visit types | <a href="appointments.php?visit_type=follow_up">Follow-ups only</a>
        <?php endif; ?>
    </p>

    <table border="1" cellpadding="6">
        <tr>
            <th>Date</th>
            <th>MRN</th>
            <th>Patient</th>
            <th>Doctor</th>
            <th>Type</th>
            <th>Fee</th>
            <th>Status</th>
        </tr>
        <?php foreach ($appointments as $a): ?>
        <tr>
            <td><?php echo htmlspecialchars($a['appointment_date']); ?></td>
            <td><?php echo htmlspecialchars($a['mrn']); ?></td>
            <td><?php echo htmlspecialchars($a['first_name'] . ' ' . $a['last_name']); ?></td>
            <td><?php echo htmlspecialchars($a['doctor_name']); ?></td>
            <td><?php echo htmlspecialchars($a['visit_type']); ?></td>
            <td>$<?php echo number_format($a['consultation_fee'], 2); ?></td>
            <td><?php echo htmlspecialchars($a['status']); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
