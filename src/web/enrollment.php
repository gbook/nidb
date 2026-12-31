<?
 // ------------------------------------------------------------------------------
 // NiDB enrollment.php
 // Copyright (C) 2004 - 2026
 // Gregory A Book <gregory.book@hhchealth.org> <gbook@gbook.org>
 // Olin Neuropsychiatry Research Center, Hartford Hospital
 // ------------------------------------------------------------------------------
 // GPLv3 License:

 // This program is free software: you can redistribute it and/or modify
 // it under the terms of the GNU General Public License as published by
 // the Free Software Foundation, either version 3 of the License, or
 // (at your option) any later version.

 // This program is distributed in the hope that it will be useful,
 // but WITHOUT ANY WARRANTY; without even the implied warranty of
 // MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 // GNU General Public License for more details.

 // You should have received a copy of the GNU General Public License
 // along with this program.  If not, see <http://www.gnu.org/licenses/>.
 // ------------------------------------------------------------------------------

	define("LEGIT_REQUEST", true);

	session_start();
	ob_start(); /* buffer output so POST/Redirect/GET (a header('Location') redirect) works despite the HTML rendered below */

	/* serve the IRB consent BLOB before any HTML output. The consent form is PHI belonging to the
	   enrollment, so it requires View PHI on the enrollment's project */
	if (isset($_GET['action']) && $_GET['action'] == 'viewirb') {
		require "functions.php";
		require "includes_php.php";
		$id = (int)(isset($_GET['id']) ? $_GET['id'] : 0);
		$enrollment = ($id > 0) ? GetEnrollment($id) : null;
		if ($enrollment != null) {
			$perms = GetCurrentUserProjectPermissions(array($enrollment['project_id']));
			if (!GetPerm($perms, 'viewphi', $enrollment['project_id'])) {
				while (ob_get_level() > 0) ob_end_clean();
				header('HTTP/1.1 403 Forbidden');
				exit;
			}
			$sqlstring = "select irb_consent from enrollment where enrollment_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $id);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
			mysqli_stmt_close($stmt);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			if (!empty($row['irb_consent'])) {
				while (ob_get_level() > 0) ob_end_clean();
				/* only known types are shown in the browser. Anything else, such as an HTML or SVG file
				   uploaded before types were checked, is downloaded so it can't run as script (N94) */
				$type = ConsentFileType($row['irb_consent']);
				if ($type == null)
					$type = array('mime' => 'application/octet-stream', 'ext' => 'bin', 'inline' => false);
				header('Content-Type: ' . $type['mime']);
				header('Content-Disposition: ' . ($type['inline'] ? 'inline' : 'attachment') . '; filename="irb_consent_' . $id . '.' . $type['ext'] . '"');
				header('X-Content-Type-Options: nosniff');
				echo $row['irb_consent'];
				exit;
			}
		}
		while (ob_get_level() > 0) ob_end_clean();
		header('HTTP/1.1 404 Not Found');
		exit;
	}
?>

<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB - Enrollment</title>
	</head>

<body>
	<div id="wrapper">
<?
	require "functions.php";
	require "includes_php.php";
	require "includes_html.php";
	require "menu.php";

	/* ----- setup variables ----- */
	/* mutating actions require a POST with this session's CSRF token (C1, N93) */
	$action = GetSafeAction(array('update', 'setitemcomplete', 'setitemincomplete', 'deleteenrollment'));
	$id = GetVariable("id");
	$enrollmentid = GetVariable("enrollmentid");
	$checklistitemid = GetVariable("checklistitemid");
	$completed = GetVariable("completed");
	$enrollgroup = GetVariable("enrollgroup");
	$enrollstatus = GetVariable("enrollstatus");
	$tags = GetVariable("tags");

	if (trim($enrollmentid ?? '') == "")
		$enrollmentid = $id;
	$enrollmentid = (int)$enrollmentid;
	
	/* determine action. Actions that change data run inside an output buffer, stash their messages
	   in $_SESSION['flash'], and redirect to a GET (Post/Redirect/GET) so a refresh can't re-submit */
	switch ($action) {
		case 'update':
			ob_start();
			UpdateEnrollment($enrollmentid, $completed, $enrollgroup, $enrollstatus, $tags);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo("enrollment.php?enrollmentid=$enrollmentid");
			break;
		case 'setitemcomplete':
			ob_start();
			SetItemComplete($enrollmentid, $checklistitemid);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo("enrollment.php?enrollmentid=$enrollmentid");
			break;
		case 'setitemincomplete':
			ob_start();
			SetItemIncomplete($enrollmentid, $checklistitemid);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo("enrollment.php?enrollmentid=$enrollmentid");
			break;
		case 'deleteenrollment':
			ob_start();
			$subjectid = DeleteEnrollment($enrollmentid);
			$_SESSION['flash'] = ob_get_clean();
			if ($subjectid > 0)
				RedirectTo("subjects.php?id=$subjectid");
			else
				RedirectTo("enrollment.php?enrollmentid=$enrollmentid");
			break;
		case 'displayenrollment':
			DisplayEnrollment($enrollmentid);
			break;
		default:
			DisplayEnrollment($enrollmentid);
	}
	
	
	/* ------------------------------------ functions ------------------------------------ */


	/* -------------------------------------------- */
	/* ------- CanEditEnrollment ------------------ */
	/* -------------------------------------------- */
	/* returns the enrollment row if it exists and the user has Edit Data on its project, otherwise
	   displays an error and returns null */
	function CanEditEnrollment($enrollmentRowID) {
		if ((int)$enrollmentRowID < 1) { Error("Enrollment ID blank"); return null; }

		$enrollment = GetEnrollment($enrollmentRowID);
		if ($enrollment == null) {
			Error("Invalid enrollment");
			return null;
		}
		$perms = GetCurrentUserProjectPermissions(array($enrollment['project_id']));
		if (!GetPerm($perms, 'modifydata', $enrollment['project_id'])) {
			Error("You do not have permission to edit this enrollment");
			return null;
		}
		return $enrollment;
	}


	/* -------------------------------------------- */
	/* ------- IsProjectChecklistItem ------------- */
	/* -------------------------------------------- */
	/* true if checklist item $checklistItemID belongs to project $projectRowID */
	function IsProjectChecklistItem($checklistItemID, $projectRowID) {
		$checklistItemID = (int)$checklistItemID;
		$projectRowID = (int)$projectRowID;
		$sqlstring = "select projectchecklist_id from project_checklist where projectchecklist_id = ? and project_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $checklistItemID, $projectRowID);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$checklistItemID, $projectRowID]);
		$found = (mysqli_num_rows($result) > 0);
		mysqli_stmt_close($stmt);
		return $found;
	}


	/* -------------------------------------------- */
	/* ------- SetItemComplete -------------------- */
	/* -------------------------------------------- */
	function SetItemComplete($enrollmentRowID, $checklistItemID) {
		$enrollment = CanEditEnrollment($enrollmentRowID);
		if ($enrollment == null) { return; }
		if (!IsProjectChecklistItem($checklistItemID, $enrollment['project_id'])) { Error("Invalid checklist item"); return; }
		
		$enrollmentRowID = (int)$enrollmentRowID;
		$checklistItemID = (int)$checklistItemID;
		
		$sqlstring = "insert into enrollment_checklist (enrollment_id, projectchecklist_id, iscomplete, notes, date_completed, completedby) values (?, ?, 1, null, now(), ?) on duplicate key update iscomplete = 1, date_completed = now(), completedby = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'iiss', $enrollmentRowID, $checklistItemID, $GLOBALS['username'], $GLOBALS['username']);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentRowID, $checklistItemID, $GLOBALS['username'], $GLOBALS['username']]);
		mysqli_stmt_close($stmt);
		
		Notice("Item marked as complete");
	}


	/* -------------------------------------------- */
	/* ------- SetItemIncomplete ------------------ */
	/* -------------------------------------------- */
	function SetItemIncomplete($enrollmentRowID, $checklistItemID) {
		$enrollment = CanEditEnrollment($enrollmentRowID);
		if ($enrollment == null) { return; }
		if (!IsProjectChecklistItem($checklistItemID, $enrollment['project_id'])) { Error("Invalid checklist item"); return; }
		
		$enrollmentRowID = (int)$enrollmentRowID;
		$checklistItemID = (int)$checklistItemID;
		
		$sqlstring = "insert into enrollment_checklist (enrollment_id, projectchecklist_id, iscomplete, notes, date_completed, completedby) values (?, ?, 0, null, now(), ?) on duplicate key update iscomplete = 0, date_completed = null, completedby = null";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'iis', $enrollmentRowID, $checklistItemID, $GLOBALS['username']);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentRowID, $checklistItemID, $GLOBALS['username']]);
		mysqli_stmt_close($stmt);
		
		Notice("Item marked as incomplete");
	}


	/* -------------------------------------------- */
	/* ------- ConsentFileType -------------------- */
	/* -------------------------------------------- */
	/* the type of an IRB consent file, from its content (never its name): array(mime, ext, inline), or null
	   if it isn't an accepted type. Only types that can't contain script are shown inline (N94) */
	function ConsentFileType($data) {
		$data = (string)$data;

		$finfo = new finfo(FILEINFO_MIME_TYPE);
		switch ($finfo->buffer($data)) {
			case 'application/pdf': return array('mime' => 'application/pdf', 'ext' => 'pdf', 'inline' => true);
			case 'image/png': return array('mime' => 'image/png', 'ext' => 'png', 'inline' => true);
			case 'image/jpeg': return array('mime' => 'image/jpeg', 'ext' => 'jpg', 'inline' => true);
			case 'image/tiff': return array('mime' => 'image/tiff', 'ext' => 'tif', 'inline' => false);
		}

		/* Word files are a zip (.docx) or OLE (.doc) container, which finfo doesn't always identify further,
		   so look for the part that every Word document has */
		if ((substr($data, 0, 4) === "PK\x03\x04") && (strpos($data, 'word/document') !== false))
			return array('mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'ext' => 'docx', 'inline' => false);
		if ((substr($data, 0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") && (strpos($data, "W\0o\0r\0d\0D\0o\0c\0u\0m\0e\0n\0t\0") !== false))
			return array('mime' => 'application/msword', 'ext' => 'doc', 'inline' => false);

		return null;
	}


	/* -------------------------------------------- */
	/* ------- ConsentMaxBytes -------------------- */
	/* -------------------------------------------- */
	/* largest consent file that can be stored: 10 MB, or the size of the irb_consent column if that is
	   smaller (it was a 64 KB blob before it became a mediumblob) */
	function ConsentMaxBytes() {
		$max = 10 * 1024 * 1024;
		$sqlstring = "select character_maximum_length 'maxlen' from information_schema.columns where table_schema = database() and table_name = 'enrollment' and column_name = 'irb_consent'";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$collen = (int)($row['maxlen'] ?? 0);
		return ($collen > 0) ? min($max, $collen) : $max;
	}


	/* -------------------------------------------- */
	/* ------- ReadConsentUpload ------------------ */
	/* -------------------------------------------- */
	/* contents of the uploaded consent file ($file is its $_FILES entry), or null if no file was chosen.
	   $err is set if there was a file but it can't be accepted */
	function ReadConsentUpload($file, &$err) {
		$err = "";
		if (!is_array($file) || !is_int($file['error'] ?? null) || ($file['error'] == UPLOAD_ERR_NO_FILE))
			return null;

		$max = ConsentMaxBytes();
		$toolarge = "The IRB consent file is too large. The maximum is " . HumanReadableFilesize($max);
		if (in_array($file['error'], array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)) {
			$err = $toolarge;
			return null;
		}
		if (($file['error'] != UPLOAD_ERR_OK) || !is_uploaded_file($file['tmp_name'])) {
			$err = "The IRB consent file could not be uploaded";
			return null;
		}
		if (filesize($file['tmp_name']) > $max) {
			$err = $toolarge;
			return null;
		}
		$data = file_get_contents($file['tmp_name']);
		if (($data === false) || (ConsentFileType($data) == null)) {
			$err = "The IRB consent file must be a PDF, PNG, JPEG, TIFF, or Word document";
			return null;
		}
		return $data;
	}


	/* -------------------------------------------- */
	/* ------- UpdateEnrollment ------------------- */
	/* -------------------------------------------- */
	/* group, status, and tags are project data (Edit Data on the enrollment's project). The IRB consent
	   file is PHI (Edit PHI on the enrollment's project). Fields the user can't edit are left unchanged */
	function UpdateEnrollment($id, $completed, $enrollgroup, $enrollstatus, $tags) {
		if ((int)$id < 1) { Error("Enrollment ID blank"); return; }
		$id = (int)$id;

		$enrollment = GetEnrollment($id);
		if ($enrollment == null) {
			Error("Invalid enrollment");
			return;
		}
		$perms = GetCurrentUserProjectPermissions(array($enrollment['project_id']));
		$modifydata = GetPerm($perms, 'modifydata', $enrollment['project_id']);
		$modifyphi = GetPerm($perms, 'modifyphi', $enrollment['project_id']);
		if ((!$modifydata) && (!$modifyphi)) {
			Error("You do not have permission to edit this enrollment");
			return;
		}

		/* check the uploaded consent file, if there is one, before anything is saved */
		$irbconsent = null;
		if ($modifyphi) {
			$err = "";
			$irbconsent = ReadConsentUpload($_FILES['irbconsent'] ?? null, $err);
			if ($err != "") {
				Error("$err. The enrollment was not updated");
				return;
			}
		}

		/* start a transaction */
		$sqlstring = "start transaction";
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);

		/* update the main enrollment items (group, status) */
		if ($modifydata) {
			$sqlstring = "update enrollment set enroll_subgroup = ?, enroll_status = ? where enrollment_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'ssi', $enrollgroup, $enrollstatus, $id);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollgroup, $enrollstatus, $id]);
			mysqli_stmt_close($stmt);
		}

		/* replace IRB consent BLOB if a new file was uploaded */
		if ($modifyphi && ($irbconsent !== null)) {
			$sqlstring = "update enrollment set irb_consent = ? where enrollment_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'si', $irbconsent, $id);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$irbconsent, $id]);
			mysqli_stmt_close($stmt);
		}

		/* end the transaction */
		$sqlstring = "commit";
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);

		/* update the tags (outside of the above transaction) */
		if ($modifydata) {
			$taglist = explode(',', (string)$tags);
			SetTags('enrollment', $id, $taglist);
		}

		Notice("Enrollment updated");
	}
	
	
	/* -------------------------------------------- */
	/* ------- GetEnrollmentDependents ------------ */
	/* -------------------------------------------- */
	/* returns [description => count] of the data attached to an enrollment that would be orphaned if
	   the enrollment were deleted. An empty array means the enrollment is safe to delete */
	function GetEnrollmentDependents($enrollmentRowID) {
		$enrollmentRowID = (int)$enrollmentRowID;
		$tables = array('studies' => 'studies', 'observations' => 'observations', 'interventions' => 'interventions', 'diagnosis' => 'diagnoses', 'vitals' => 'vitals', 'snp_alleles' => 'SNP alleles', 'package_enrollments' => 'packages');

		$dependents = array();
		foreach ($tables as $table => $desc) {
			$sqlstring = "select count(*) 'count' from $table where enrollment_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $enrollmentRowID);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentRowID]);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			mysqli_stmt_close($stmt);
			if ((int)$row['count'] > 0)
				$dependents[$desc] = (int)$row['count'];
		}
		return $dependents;
	}


	/* -------------------------------------------- */
	/* ------- DeleteEnrollment ------------------- */
	/* -------------------------------------------- */
	/* deletes an enrollment. Requires project admin (or site admin) on the enrollment's project, a POST
	   with this session's CSRF token, and that the enrollment has no attached data (studies,
	   observations, etc). Returns the subject ID on success, 0 otherwise */
	function DeleteEnrollment($id) {
		if ((int)$id < 1) { Error("Enrollment ID blank"); return 0; }
		$id = (int)$id;

		/* POST + CSRF token are checked by GetSafeAction() at the top of the page */

		$enrollment = GetEnrollment($id);
		if ($enrollment == null) {
			Error("Invalid enrollment");
			return 0;
		}
		$perms = GetCurrentUserProjectPermissions(array($enrollment['project_id']));
		if (!GetPerm($perms, 'projectadmin', $enrollment['project_id'])) {
			Error("Only project admins and site admins can delete an enrollment");
			return 0;
		}

		$dependents = GetEnrollmentDependents($id);
		if (count($dependents) > 0) {
			$list = array();
			foreach ($dependents as $desc => $count)
				$list[] = "$count $desc";
			Error("Enrollment not deleted. It still contains " . htmlspecialchars(implode(', ', $list)) . ", which must be moved or deleted first");
			return 0;
		}

		/* get the subject and project for the message and redirect */
		$sqlstring = "select a.subject_id, b.uid, c.project_name from enrollment a left join subjects b on a.subject_id = b.subject_id left join projects c on a.project_id = c.project_id where a.enrollment_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$subjectid = (int)($row['subject_id'] ?? 0);
		$uid = $row['uid'] ?? '';
		$projectname = $row['project_name'] ?? '';

		/* delete the enrollment and its own metadata */
		MySQLiQuery("start transaction", __FILE__, __LINE__);
		foreach (array('enrollment_checklist', 'enrollment_missingdata', 'tags', 'subject_altuid', 'enrollment') as $table) {
			$sqlstring = "delete from $table where enrollment_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $id);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
			mysqli_stmt_close($stmt);
		}
		MySQLiQuery("commit", __FILE__, __LINE__);

		Notice("Deleted enrollment of " . htmlspecialchars($uid) . " in " . htmlspecialchars($projectname));
		return $subjectid;
	}


	/* -------------------------------------------- */
	/* ------- GetAdjacentEnrollmentInProject ----- */
	/* -------------------------------------------- */
	function GetAdjacentEnrollmentInProject($enrollmentRowID, $projectRowID, $direction) {
		$enrollmentRowID = (int)$enrollmentRowID;
		$projectRowID = (int)$projectRowID;
		$direction = strtolower(trim($direction));

		if (($enrollmentRowID < 1) || ($projectRowID < 1)) {
			return false;
		}

		$sqlstring = "select b.uid from enrollment a left join subjects b on a.subject_id = b.subject_id where a.enrollment_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $enrollmentRowID);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentRowID]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		if (!$row) {
			return false;
		}

		$uid = $row['uid'];
		if ($direction == "previous") {
			$sqlstring = "select a.enrollment_id 'enrollmentRowID', b.subject_id 'subjectRowID', b.uid from enrollment a left join subjects b on a.subject_id = b.subject_id where a.project_id = ? and (b.uid < ? or (b.uid = ? and a.enrollment_id < ?)) order by b.uid desc, a.enrollment_id desc limit 1";
		}
		else {
			$sqlstring = "select a.enrollment_id 'enrollmentRowID', b.subject_id 'subjectRowID', b.uid from enrollment a left join subjects b on a.subject_id = b.subject_id where a.project_id = ? and (b.uid > ? or (b.uid = ? and a.enrollment_id > ?)) order by b.uid asc, a.enrollment_id asc limit 1";
		}
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'issi', $projectRowID, $uid, $uid, $enrollmentRowID);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$projectRowID, $uid, $uid, $enrollmentRowID]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);

		return $row;
	}
	
	
	/* -------------------------------------------- */
	/* ------- DisplayEnrollment ------------------ */
	/* -------------------------------------------- */
	/* Enrollment details and checklist are project data: shown with View Data, editable with Edit Data
	   on the enrollment's project. The IRB consent file is PHI: View/Edit PHI on the enrollment's project. Otherwise each value is
	   replaced by the 'no view permissions' box */
	function DisplayEnrollment($id) {
		ShowFlashMessage();

		if (($id == '') || ($id == 0)) {
			Error("Enrollment ID blank");
			return;
		}
		$id = (int)$id;

		/* get all the information about the enrollment */
		$sqlstring = "select a.*, b.project_name, b.project_costcenter, c.uid from enrollment a left join projects b on a.project_id = b.project_id left join subjects c on a.subject_id = c.subject_id where a.enrollment_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		if (!$row) {
			Error("Enrollment not found");
			return;
		}
		$projectname = htmlspecialchars($row['project_name'] ?? '');
		$projectnumber = htmlspecialchars($row['project_costcenter'] ?? '');
		$projectid = (int)$row['project_id'];
		$uid = htmlspecialchars($row['uid'] ?? '');
		$subjectid = (int)$row['subject_id'];
		$enrollmentid = (int)$row['enrollment_id'];
		$enroll_startdate = $row['enroll_startdate'];
		$enrollgroup = $row['enroll_subgroup'];
		$enrollstatus = $row['enroll_status'];
		$has_irb_consent = !empty($row['irb_consent']);

		/* permissions */
		$sp = GetSubjectPermissions($subjectid);
		$noperm = NoViewPermission();

		/* users with no permissions on any of the subject's projects may only see that the subject exists */
		if (!$sp['hasaccess']) {
			?>
			<div class="ui text container">
				<h1 class="ui top attached header center aligned black segment" style="background-color: #ffffcc"><span class="tt"><?=$uid?></span></h1>
				<div class="ui bottom attached segment">
					You do not have permissions on any of the projects this subject is enrolled in.
				</div>
			</div>
			<?
			return;
		}

		$perms = GetCurrentUserProjectPermissions(array($projectid));
		$viewdata = GetPerm($perms, 'viewdata', $projectid);
		$modifydata = GetPerm($perms, 'modifydata', $projectid);
		$projectadmin = GetPerm($perms, 'projectadmin', $projectid);
		/* the IRB consent file is PHI belonging to this enrollment, so it uses the PHI permissions on the
		   enrollment's project (not the subject-level PHI used for demographics) */
		$viewphi = GetPerm($perms, 'viewphi', $projectid);
		$modifyphi = GetPerm($perms, 'modifyphi', $projectid);
		$canedit = ($modifydata || $modifyphi);
		DisplayPermissions($perms);

		/* project admins and site admins may delete the enrollment, but only once it has no attached data */
		if ($projectadmin) {
			$dependents = GetEnrollmentDependents($enrollmentid);
			$deletelist = array();
			foreach ($dependents as $desc => $count)
				$deletelist[] = "$count $desc";
			$deleteconfirm = json_encode("Delete the enrollment of " . ($row['uid'] ?? '') . " in " . ($row['project_name'] ?? '') . "? This cannot be undone.");
		}

		$previousenrollment = GetAdjacentEnrollmentInProject($enrollmentid, $projectid, "previous");
		$nextenrollment = GetAdjacentEnrollmentInProject($enrollmentid, $projectid, "next");

		$tags = GetTags('enrollment', $id);

		/* get alternate subject IDs */
		$altuids = GetAlternateUIDs($subjectid, $enrollmentid);

		/* display the enrollment table */
		if ($modifydata) {
			?>
			<datalist id="enrollsubgroup">
			<?
				$sqlstring = "select distinct(enroll_subgroup) from enrollment where project_id = ? order by enroll_subgroup";
				$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
				mysqli_stmt_bind_param($stmt, 'i', $projectid);
				$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$projectid]);
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					?><option value="<?=htmlspecialchars($row['enroll_subgroup'] ?? '')?>"><?
				}
				mysqli_stmt_close($stmt);
			?>
			</datalist>
			<?
		}
		?>
		
		<div class="ui text container">
			<div class="ui top attached segment header">
				<div class="ui grid">
					<div class="twelve wide column">
						<div class="ui aligned segment" style="background-color: #ffffcc">
							<div class="ui three column grid">
								<div class="left aligned column">
									<? if ($previousenrollment) { ?>
									<a class="ui compact basic yellow icon button" href="enrollment.php?enrollmentid=<?=$previousenrollment['enrollmentRowID']?>" title="Previous subject <?=htmlspecialchars($previousenrollment['uid'] ?? '')?> in <?=$projectname?>"><i class="chevron left icon"></i></a>
									<? } else { ?>
									<div class="ui compact basic yellow disabled icon button" title="No previous subject in <?=$projectname?>"><i class="chevron left icon"></i></div>
									<? } ?>
								</div>
								<div class="ui center aligned column">
									<a href="subjects.php?subjectid=<?=$subjectid?>"><span style="font-size: 22pt; font-weight: bold;" class="tt"><?=$uid?></span></a>
								</div>
								<div class="right aligned column">
									<? if ($nextenrollment) { ?>
									<a class="ui compact basic yellow icon button" href="enrollment.php?enrollmentid=<?=$nextenrollment['enrollmentRowID']?>" title="Next subject <?=htmlspecialchars($nextenrollment['uid'] ?? '')?> in <?=$projectname?>"><i class="chevron right icon"></i></a>
									<? } else { ?>
									<div class="ui compact basic yellow disabled icon button" title="No next subject in <?=$projectname?>"><i class="chevron right icon"></i></div>
									<? } ?>
								</div>
							</div>
							<? if (!$viewdata) { ?>
							<br>
							<?=$noperm?>
							<? } elseif (count($altuids) > 0) { ?>
							<br>
							<tt><?=implode2('<br>', array_map('htmlspecialchars', $altuids))?></tt>
							<? } ?>
						</div>
					</div>
					<div class="four wide right aligned column">
						<a href="projects.php?id=<?=$projectid?>"><i class="external alternate icon"></i> <?=$projectname?> (<?=$projectnumber?>)</a>
					</div>
				</div>
			</div>

			<div class="ui black top attached segment">
				<h2 class="ui header">
					Enrollment Details
				</h2>
			</div>
			<? if ($canedit) { ?>
			<form method="post" action="enrollment.php" class="ui form" enctype="multipart/form-data">
			<input type="hidden" name="action" value="update">
			<?=CSRFTokenField()?>
			<input type="hidden" name="id" value="<?=$enrollmentid?>">
			<? } ?>
			<table class="ui basic celled attached table">
				<tr>
					<td class="right aligned"><b>Enrollment date</b></td>
					<td><?=($viewdata ? htmlspecialchars($enroll_startdate ?? '') : $noperm)?></td>
				</tr>
				<tr>
					<td class="right aligned"><b>Enrollment group</b></td>
					<td>
						<? if ($modifydata) { ?>
						<input type="text" name="enrollgroup" list="enrollsubgroup" value="<?=htmlspecialchars($enrollgroup ?? '')?>">
						<? } elseif ($viewdata) { echo htmlspecialchars($enrollgroup ?? ''); } else { echo $noperm; } ?>
					</td>
				</tr>
				<tr>
					<td class="right aligned"><b>Enrollment status</b></td>
					<td>
						<? if ($modifydata) { ?>
						<select name="enrollstatus" class="ui dropdown">
							<option value="" <? if ($enrollstatus == "") { echo "selected"; } ?>>(Select status)</option>
							<option value="consented" <? if ($enrollstatus == "consented") { echo "selected"; } ?>>Consented</option>
							<option value="enrolled" <? if ($enrollstatus == "enrolled") { echo "selected"; } ?>>Enrolled</option>
							<option value="completed" <? if ($enrollstatus == "completed") { echo "selected"; } ?>>Completed</option>
							<option value="excluded" <? if ($enrollstatus == "excluded") { echo "selected"; } ?>>EXCLUDED</option>
						</select>
						<? } elseif ($viewdata) { echo htmlspecialchars($enrollstatus ?? ''); } else { echo $noperm; } ?>
					</td>
				</tr>
				<tr>
					<td class="right aligned"><b>IRB Consent</b></td>
					<td>
						<? if (!$viewphi) { echo $noperm; } else { ?>
							<? if ($has_irb_consent) { ?><a href="enrollment.php?action=viewirb&id=<?=$enrollmentid?>" target="_blank">View current file</a><br><? } elseif (!$modifyphi) { ?>None<? } ?>
							<? if ($modifyphi) { ?>
							<div class="ui file input">
								<input type="file" name="irbconsent" accept=".pdf,.png,.jpg,.jpeg,.tif,.tiff,.doc,.docx">
							</div>
							<br><span class="ui grey text">PDF, PNG, JPEG, TIFF, or Word. Maximum <?=HumanReadableFilesize(ConsentMaxBytes())?></span>
							<? } ?>
						<? } ?>
					</td>
				</tr>
				<tr>
					<td class="right aligned"><b>Tags</b></td>
					<td>
						<? if ($modifydata) { ?>
						<input type="text" name="tags" value="<?=htmlspecialchars(implode2(', ', $tags))?>">
						<? } elseif ($viewdata) { echo DisplayTags($tags, 'enrollment'); } else { echo $noperm; } ?>
					</td>
				</tr>
			</table>
			<? if ($canedit) { ?>
			<div class="ui bottom attached right aligned clearing segment">
				<? if ($projectadmin) {
					if (count($deletelist) > 0) { ?>
					<span style="float: left" title="Enrollment contains <?=htmlspecialchars(implode(', ', $deletelist))?>. Move or delete them before deleting the enrollment"><button class="ui red disabled button" type="button">Delete Enrollment</button></span>
					<? } else { ?>
					<button class="ui red left floated button" type="submit" form="deleteenrollmentform" onclick="return confirm(<?=htmlspecialchars($deleteconfirm, ENT_QUOTES)?>);">Delete Enrollment</button>
					<? }
				} ?>
				<input class="ui primary button" type="submit" value="Save">
			</div>
			</form>
			<? if ($projectadmin && (count($deletelist) == 0)) { ?>
			<form method="post" action="enrollment.php" id="deleteenrollmentform">
				<input type="hidden" name="action" value="deleteenrollment">
				<input type="hidden" name="id" value="<?=$enrollmentid?>">
				<?=CSRFTokenField()?>
			</form>
			<? } ?>
			<? } ?>
		</div>
		
		<br>
		
		<div class="ui container">
			<!-- *********** Checklist *********** -->
			<div class="ui black top attached segment">
				<div class="ui two column grid">
					<div class="ui column">
						<h2 class="ui header">
							Enrollment Checklist
						</h2>
					</div>
					<div class="ui right aligned column">
						<? if ($projectadmin) { ?>
						<a href="projectchecklist.php?action=editchecklist&projectid=<?=$projectid?>" class="ui basic green button">Edit checklist</a>
						<? } ?>
					</div>
				</div>
			</div>
			<?
			if (!$viewdata) {
				?>
				<div class="ui bottom attached center aligned segment">
					<?=$noperm?>
				</div>
				<?
			}
			else {
				/* get the main checklist items */
				$checklist = array();
				$sqlstring = "select * from project_checklist where project_id = ? order by item_order asc";
				$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
				mysqli_stmt_bind_param($stmt, 'i', $projectid);
				$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$projectid]);
				mysqli_stmt_close($stmt);
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					$item = array();
					$item['enrollmentRowID'] = $enrollmentid;
					$item['itemRowID'] = (int)$row['projectchecklist_id'];
					$item['itemOrder'] = $row['item_order'];
					$item['itemName'] = $row['item_name'];
					$item['itemDesc'] = $row['item_desc'];
					$item['itemType'] = $row['item_type'];
					$item['imagingModality'] = $row['imaging_modality'];
					$item['mappedName'] = $row['mapped_name'];
					$item['expectedCount'] = $row['expected_count'];
					$item['instrumentId'] = $row['instrument_id'];
					$item['canEdit'] = $modifydata;
					
					$checklist[] = $item;
				}
				?>
				<table class="ui very compact celled selectable bottom attached table">
					<thead>
						<tr>
							<th>Item</th>
							<th>Type</th>
							<th>Date</th>
							<th>Experimenter</th>
							<th>Matched Data</th>
							<th>Completed</th>
						</tr>
					</thead>
					<?
					foreach ($checklist as $item) {
						switch ($item['itemType']) {
							case "Checkbox":
								DisplayChecklistItemCheckbox($item);
								break;
							case "Imaging":
								DisplayChecklistItemImaging($item);
								break;
							case "Intervention":
								DisplayChecklistItemIntervention($item);
								break;
							case "Observation":
								DisplayChecklistItemObservation($item);
								break;
							case "Diagnosis":
								DisplayChecklistItemDiagnosis($item);
								break;
							case "Instrument":
								DisplayChecklistItemInstrument($item);
								break;
							default:
								DisplayChecklistItemDefault($item);
						}
					}
					?>
				</table>
				<?
			}
			?>
			<script>
				$(function() {
					$('.checklist-html-tooltip').tooltip({
						items: '.checklist-html-tooltip',
						content: function() { return $(this).attr('data-html'); }
					});
					$('.ui.modal').modal();
					document.cookie = 'lastenrollmentid=<?=(int)$enrollmentid?>; path=/; SameSite=Lax';
				});
			</script>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- ChecklistToggle -------------------- */
	/* -------------------------------------------- */
	/* completed/not-completed icon for a manually checked item. Users with Edit Data get a button
	   (POST) that toggles it, everyone else just sees the icon */
	function ChecklistToggle($item, $isComplete) {
		$icon = $isComplete ? "green check circle" : "grey circle outline";
		if (!($item['canEdit'] ?? false)) {
			return "<i class='$icon icon'></i>";
		}
		$action = $isComplete ? "setitemincomplete" : "setitemcomplete";
		$title = $isComplete ? "Mark as incomplete" : "Mark as complete";
		return "<form method='post' action='enrollment.php' style='display: inline; margin: 0px'>
			<input type='hidden' name='action' value='$action'>
			" . CSRFTokenField() . "
			<input type='hidden' name='enrollmentid' value='" . (int)$item['enrollmentRowID'] . "'>
			<input type='hidden' name='checklistitemid' value='" . (int)$item['itemRowID'] . "'>
			<button type='submit' title='$title' style='background: none; border: none; padding: 0px; cursor: pointer'><i class='$icon icon'></i></button>
		</form>";
	}


	/* -------------------------------------------- */
	/* ------- GetMappedNameList ------------------ */
	/* -------------------------------------------- */
	function GetMappedNameList($mappedNameStr) {
		
		$names = array();
		
		/* check if it contains an ampersand, which means an AND search */
		if (stripos($mappedNameStr, '&') !== false) {
			$names = explode("&", $mappedNameStr);
			$names = array_map('trim', $names);
			$logic = "AND";
		}
		else {
			$names = explode(",", $mappedNameStr);
			$names = array_map('trim', $names);
			$logic = "OR";
		}
		
		//PrintVariable($names);
		//PrintVariable($logic);
		
		return [$names, $logic];
	}
	
	
	/* -------------------------------------------- */
	/* ------- BuildItemTooltip ------------------- */
	/* -------------------------------------------- */
	function BuildItemTooltip($item) {
		$name     = htmlspecialchars($item['itemName'] ?? '');
		$type     = htmlspecialchars($item['itemType'] ?? '');
		$modality = htmlspecialchars($item['imagingModality'] ?? '');
		$mapped   = htmlspecialchars($item['mappedName'] ?? '');
		$count    = htmlspecialchars($item['expectedCount'] ?? '');

		$html = "<b>Name:</b> $name<br><b>Type:</b> $type<br><b>Modality:</b> $modality<br><b>Mapped name:</b> $mapped<br><b>Expected count:</b> $count";

		return htmlspecialchars($html, ENT_QUOTES);
	}


	/* -------------------------------------------- */
	/* ------- DisplayItemModal ------------------- */
	/* -------------------------------------------- */
	function DisplayItemModal($item) {
		?>
		<div class="ui small modal" id="item-modal-<?=$item['itemRowID']?>">
			<div class="header"><?=htmlspecialchars($item['itemName'] ?? '')?></div>
			<div class="content">
				<table class="ui celled very compact small table">
					<tbody>
						<tr><td><b>Type</b></td><td><?=htmlspecialchars($item['itemType'] ?? '')?></td></tr>
						<tr><td><b>Modality</b></td><td><?=htmlspecialchars($item['imagingModality'] ?? '')?></td></tr>
						<tr><td><b>Mapped name</b></td><td><?=htmlspecialchars($item['mappedName'] ?? '')?></td></tr>
						<tr><td><b>Expected count</b></td><td><?=htmlspecialchars($item['expectedCount'] ?? '')?></td></tr>
					</tbody>
				</table>
			</div>
			<div class="actions">
				<div class="ui cancel button">Close</div>
			</div>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayFoundImagingModal ----------- */
	/* -------------------------------------------- */
	function DisplayFoundImagingModal($data, $item) {
		?>
		<div class="ui small modal" id="found-data-modal-<?=$item['itemRowID']?>">
			<div class="header">Matched series</div>
			<div class="content">
				<table class="ui celled very compact small table">
					<thead>
						<tr>
							<th colspan="3">Study</th>
							<th colspan="3">Series</th>
						</tr>
						<tr>
							<th>No.</th>
							<th>Desc</th>
							<th>Date</th>
							<th>No.</th>
							<th>Desc</th>
							<th>Date</th>
						</tr>
					</thead>
					<tbody>
						<? foreach ($data as $d) { ?>
						<tr>
							<td><?=htmlspecialchars($d['StudyNumber'] ?? '')?></td>
							<td><a href="studies.php?id=<?=(int)$d['StudyRowID']?>"><?=htmlspecialchars($d['StudyDescription'] ?? '')?></a></td>
							<td><?=htmlspecialchars($d['StudyDatetime'] ?? '')?></td>
							<td><?=htmlspecialchars($d['SeriesNumber'] ?? '')?></td>
							<td><?=htmlspecialchars($d['SeriesDescription'] ?? '')?></td>
							<td><?=htmlspecialchars($d['SeriesDatetime'] ?? '')?></td>
						</tr>
						<? } ?>
					</tbody>
				</table>
			</div>
			<div class="actions">
				<div class="ui cancel button">Close</div>
			</div>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayFoundNonImagingModal -------- */
	/* -------------------------------------------- */
	function DisplayFoundNonImagingModal($data, $item) {
		?>
		<div class="ui small modal" id="found-data-modal-<?=$item['itemRowID']?>">
			<div class="header">Matched data</div>
			<div class="content">
				<table class="ui celled very compact small table">
					<thead>
						<tr>
							<th>Name</th>
							<th>Value</th>
							<th>Date</th>
							<th>Duration</th>
							<th>Rater</th>
							<th>Notes</th>
						</tr>
					</thead>
					<tbody>
						<? foreach ($data as $d) { ?>
						<tr>
							<td><?=htmlspecialchars($d['Name'] ?? '')?></td>
							<td><?=htmlspecialchars($d['Value'] ?? '')?></td>
							<td><?=htmlspecialchars($d['Startdate'] ?? '')?></td>
							<td><?=htmlspecialchars($d['Duration'] ?? '')?></td>
							<td><?=htmlspecialchars($d['Rater'] ?? '')?></td>
							<td><?=htmlspecialchars($d['Notes'] ?? '')?></td>
						</tr>
						<? } ?>
					</tbody>
				</table>
			</div>
			<div class="actions">
				<div class="ui cancel button">Close</div>
			</div>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayFoundDiagnosisModal --------- */
	/* -------------------------------------------- */
	function DisplayFoundDiagnosisModal($data, $item) {
		?>
		<div class="ui small modal" id="found-data-modal-<?=$item['itemRowID']?>">
			<div class="header">Matched diagnoses</div>
			<div class="content">
				<table class="ui celled very compact small table">
					<thead>
						<tr>
							<th>ICD-10 Code</th>
							<th>Description</th>
							<th>Start Date</th>
							<th>End Date</th>
						</tr>
					</thead>
					<tbody>
						<? foreach ($data as $d) { ?>
						<tr>
							<td><?=htmlspecialchars($d['Code'] ?? '')?></td>
							<td><?=htmlspecialchars($d['Description'] ?? '')?></td>
							<td><?=htmlspecialchars($d['StartDate'] ?? '')?></td>
							<td><?=htmlspecialchars($d['EndDate'] ?? '')?></td>
						</tr>
						<? } ?>
					</tbody>
				</table>
			</div>
			<div class="actions">
				<div class="ui cancel button">Close</div>
			</div>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayInstrumentProgressModal ----- */
	/* -------------------------------------------- */
	function DisplayInstrumentProgressModal($expectedItems, $collectedSet, $item) {
		?>
		<div class="ui small modal" id="instrument-progress-modal-<?=$item['itemRowID']?>">
			<div class="header">Instrument items — <?=htmlspecialchars($item['itemName'] ?? '')?></div>
			<div class="content">
				<table class="ui celled very compact small table">
					<thead>
						<tr>
							<th>Item</th>
							<th>Status</th>
						</tr>
					</thead>
					<tbody>
						<? foreach ($expectedItems as $ename) { ?>
						<? $done = isset($collectedSet[strtolower(trim($ename))]); ?>
						<tr>
							<td><?=htmlspecialchars($ename)?></td>
							<td>
								<? if ($done) { ?>
								<i class="green check circle icon"></i> Complete
								<? } else { ?>
								<i class="grey circle outline icon"></i> Incomplete
								<? } ?>
							</td>
						</tr>
						<? } ?>
					</tbody>
				</table>
			</div>
			<div class="actions">
				<div class="ui cancel button">Close</div>
			</div>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayChecklistItemCheckbox ------- */
	/* -------------------------------------------- */
	/**
		Checkbox items come from the enrollment_checklist table
		- This item is checked to indicate the item has been completed
	*/
	function DisplayChecklistItemCheckbox($item) {
		$enrollmentRowID = (int)$item['enrollmentRowID'];
		$itemRowID = (int)$item['itemRowID'];
		$completedDate = '';
		$completedBy = '';
		$isComplete = false;
		$data = array();
		$descs = array();
		$completedates = array();
		$raters = array();
		
		$sqlstring = "select * from enrollment_checklist where enrollment_id = ? and projectchecklist_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $item['enrollmentRowID'], $item['itemRowID']);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$item['enrollmentRowID'], $item['itemRowID']]);
		mysqli_stmt_close($stmt);
		if (mysqli_num_rows($result) > 0) {
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			$isComplete = $row['iscomplete'];
			$notes = $row['notes'];
			$completedDate = $row['date_completed'];
			$completedBy = $row['completedby'];
		}
		?>
			<tr>
				<td><?=htmlspecialchars($item['itemName'] ?? '')?></td>
				<td>Checkbox <i class="checklist-html-tooltip ui list icon right floated" data-html="<?=BuildItemTooltip($item)?>"></i></td>
				<td><?=htmlspecialchars($completedDate ?? '')?></td>
				<td><?=htmlspecialchars($completedBy ?? '')?></td>
				<td></td>
				<td><?=ChecklistToggle($item, $isComplete)?></td>
			</tr>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayChecklistItemImaging -------- */
	/* -------------------------------------------- */
	/**
		Items come from the *_series tables
		- This is checked if the series_desc exists at least once in one of the enrolled studies
	*/
	function DisplayChecklistItemImaging($item) {
		$enrollmentRowID = (int)$item['enrollmentRowID'];
		$itemRowID = (int)$item['itemRowID'];
		$completedDate = '';
		$completedBy = '';
		$isComplete = false;
		$data = array();
		$descs = array();
		$completedates = array();
		$raters = array();
		
		/* get the mapped names */
		[$names, $logic] = GetMappedNameList($item['mappedName']);
		
		/* first check if this item is marked in the enrollment_checklist table,
		   then check if the item exists in the imaging series table,
		   display both, but the checklist table supercedes the imaging table
		*/
		$sqlstring = "select * from enrollment_checklist where enrollment_id = ? and projectchecklist_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $item['enrollmentRowID'], $item['itemRowID']);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$item['enrollmentRowID'], $item['itemRowID']]);
		mysqli_stmt_close($stmt);
		if (mysqli_num_rows($result) > 0) {
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			$isComplete = $row['iscomplete'];
			$notes = $row['notes'];
			$completedDate = $row['date_completed'];
			$completedBy = $row['completedby'];
		}
		
		/* get list of studies for this enrollment */
		$studyids = GetStudiesByEnrollmentID($enrollmentRowID);
		
		if (count($studyids) > 0) {
			//PrintVariable($protocol);
			$protocols = array_map('trim', explode(',', $item['mappedName']));
			/* check for valid modality using validated helper */
			$tableName = GetSeriesTableName($item['imagingModality']);
			if ($tableName !== '') {
				if ($logic == "OR") {
					$studyPlaceholders = implode(',', array_fill(0, count($studyids), '?'));
					$protocolPlaceholders = implode(',', array_fill(0, count($protocols), '?'));
					$sqlstring = "select * from $tableName a left join studies b on a.study_id = b.study_id where a.study_id in ($studyPlaceholders) and a.series_desc in ($protocolPlaceholders)";
					$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
					$types = str_repeat('i', count($studyids)) . str_repeat('s', count($protocols));
					$params = array_merge($studyids, $protocols);
				}
				else {
					$studyPlaceholders = implode(',', array_fill(0, count($studyids), '?'));
					foreach ($names as $name) {
						$descs[] = "a.series_desc = ?";
					}
					$protocolPlaceholders = implode(' AND ', $descs);
					$sqlstring = "select * from $tableName a left join studies b on a.study_id = b.study_id where a.study_id in ($studyPlaceholders) and ($protocolPlaceholders)";
					$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
					$types = str_repeat('i', count($studyids)) . str_repeat('s', count($names));
					$params = array_merge($studyids, $names);
				}
				//PrintVariable(DebugSQLBoundStatement($sqlstring, $params));
				
				mysqli_stmt_bind_param($stmt, $types, ...$params);
				$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
				mysqli_stmt_close($stmt);
				$data = array();
				if (mysqli_num_rows($result) > 0) {
					while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
						$completedates[] = date('M j, Y', strtotime($row['series_datetime']));
						/* StudyNumber, SeriesDesc, SeriesDatetime */
						//$series_datetime = date('M j, Y g:ia',strtotime($row['series_datetime']));
						$d['StudyNumber'] = $row['study_num'];
						$d['StudyDescription'] = $row['study_desc'];
						$d['StudyDatetime'] = $row['study_datetime'];
						$d['SeriesDatetime'] = $row['series_datetime'];
						$d['SeriesNumber'] = $row['series_num'];
						$d['SeriesDescription'] = $row['series_desc'];
						$d['StudyRowID'] = $row['study_id'];
						
						$data[] = $d;
					}
					$completedDate = implode2('<br>', array_map('htmlspecialchars', array_unique($completedates)));
					$isComplete = true;
				}
				else {
					$isComplete = false;
				}
			}
		}
		?>
		<tr>
			<td><?=htmlspecialchars($item['itemName'] ?? '')?></td>
			<td>
				Imaging <i class="ui list icon right floated" style="cursor:pointer" onclick="$('#item-modal-<?=$itemRowID?>').modal('show')"></i>
			</td>
			<td><?=$completedDate?></td>
			<td><?=htmlspecialchars($completedBy ?? '')?></td>
			<? if (count($data) > 0) { ?>
			<td style="cursor:pointer; text-decoration: underline dotted blue" onclick="$('#found-data-modal-<?=$itemRowID?>').modal('show')">
				<?=count($data)?> <?=htmlspecialchars($item['imagingModality'] ?? '')?> series
				<? DisplayFoundImagingModal($data, $item); ?>
			</td>
			<? } else { ?>
			<td></td>
			<? } ?>
			<td>
				<? if ($isComplete) { ?>
				<i class='green check circle icon'></i>
				<? } else { ?>
				<i class='grey circle outline icon'></i>
				<? } ?>
				<!-- modal dialog, needs to be within a <td> element -->
				<? DisplayItemModal($item); ?>
			</td>
		</tr>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayChecklistItemObservation ---- */
	/* -------------------------------------------- */
	/**
		Items come from the observations table
		- The table will display a checkmark for complete, if the variables in the observations table match the mapped_names
	*/
	function DisplayChecklistItemObservation($item) {
		$enrollmentRowID = (int)$item['enrollmentRowID'];
		$itemRowID = (int)$item['itemRowID'];
		$completedDate = '';
		$completedBy = '';
		$isComplete = false;
		$data = array();
		$descs = array();
		$completedates = array();
		$raters = array();

		/* get the mapped names */
		[$observations, $logic] = GetMappedNameList($item['mappedName']);
		
		if ($logic == "OR") {
			$obsvPlaceholders = implode(',', array_fill(0, count($observations), '?')); /* create list of ?,?,? bound parameter placeholders */
			$sqlstring = "select * from observations where enrollment_id = ? and observation_name in ($obsvPlaceholders)";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			$types = 'i' . str_repeat('s', count($observations)); /* create the list of bound datatypes (iiisss, etc) */
			$params = array_merge([$enrollmentRowID], $observations); /* merge the values into a single array for SQL debugging later */
		}
		else {
			foreach ($observations as $obsv) {
				$descs[] = "observation_name = ?";
			}
			$obsvPlaceholders = implode(' AND ', $descs);
			$sqlstring = "select * from observations where enrollment_id = ? and ($obsvPlaceholders)";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			$types = 'i' . str_repeat('s', count($observations));
			$params = array_merge([$enrollmentRowID], $observations);
		}
		
		//PrintVariable(DebugSQLBoundStatement($sqlstring, $params));
		
		mysqli_stmt_bind_param($stmt, $types, ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);
		$data = array();
		if (mysqli_num_rows($result) > 0) {
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				/* collect the found data */
				$d['Name'] = $row['observation_name'];
				$d['Notes'] = $row['observation_notes'];
				$d['Instrument'] = $row['observation_instrument'];
				$d['Description'] = $row['observation_desc'];
				$d['Value'] = $row['observation_value'];
				$d['Startdate'] = $row['observation_startdate'];
				$d['Duration'] = $row['observation_duration'];
				$d['Rater'] = $row['observation_rater'];
				$data[] = $d;
				
				/* quick displayed info */
				if ((int)substr((string)$row['observation_startdate'], 0, 4) > 0)   /* the date can be unknown */
					$completedates[] = date('M j, Y', strtotime($row['observation_startdate']));
				$raters[] = $row['observation_rater'];
			}
			$completedDate = htmlspecialchars(implode2(',', array_unique($completedates)));
			$completedBy = implode2(',',array_unique($raters));
			$isComplete = true;
		}
		else {
			$isComplete = false;
		}
		?>
		<tr>
			<td><?=htmlspecialchars($item['itemName'] ?? '')?></td>
			<td>
				Observation <i class="ui list icon right floated" style="cursor:pointer" onclick="$('#item-modal-<?=$itemRowID?>').modal('show')"></i>
			</td>
			<td><?=$completedDate?></td>
			<td><?=htmlspecialchars($completedBy ?? '')?></td>
			<? if (count($data) > 0) { ?>
			<td style="cursor:pointer; text-decoration: underline dotted blue" onclick="$('#found-data-modal-<?=$itemRowID?>').modal('show')">
				<?=count($data)?> observations
				<? DisplayFoundNonImagingModal($data, $item); ?>
			</td>
			<? } else { ?>
			<td></td>
			<? } ?>
			<td>
				<? if ($isComplete) { ?>
				<i class='green check circle icon'></i>
				<? } else { ?>
				<i class='grey circle outline icon'></i>
				<? } ?>
				<!-- modal dialog, needs to be within a <td> element -->
				<? DisplayItemModal($item); ?>
			</td>
		</tr>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayChecklistItemInstrument ----- */
	/* -------------------------------------------- */
	/**
		Items come from the observations table, matched by instrumentitem_id (if it exists)
		- Displays a checkmark if any observations exist for this enrollment with the linked instrument
	*/
	function DisplayChecklistItemInstrument($item) {
		$enrollmentRowID = (int)$item['enrollmentRowID'];
		$itemRowID = (int)$item['itemRowID'];
		$completedDate = '';
		$completedBy = '';
		$isComplete = false;
		$data = array();
		$descs = array();
		$completedates = array();
		$raters = array();
		$instrumentId = (int)($item['instrumentId'] ?? 0);

		$completedDate = '';
		$completedBy = '';
		$isComplete = false;
		$data = array();
		$expectedItems = array();
		$collectedSet = array();
		$totalItems = 0;
		$completedItems = 0;
		$pct = 0;

		/* check for manual override in enrollment_checklist */
		$sqlstring = "select * from enrollment_checklist where enrollment_id = ? and projectchecklist_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $enrollmentRowID, $itemRowID);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentRowID, $itemRowID]);
		mysqli_stmt_close($stmt);
		if (mysqli_num_rows($result) > 0) {
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			$isComplete = (bool)$row['iscomplete'];
			$completedDate = $row['date_completed'];
			$completedBy = $row['completedby'];
		}
		else {
			if ($instrumentId > 0) {
				/* get the expected items for this instrument */
				$sqlstring = "select item_name from instrument_items where instrument_id = ? order by item_order asc";
				$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
				mysqli_stmt_bind_param($stmt, 'i', $instrumentId);
				$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$instrumentId]);
				mysqli_stmt_close($stmt);
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					$expectedItems[] = $row['item_name'];
				}

				/* get collected observations for this enrollment+instrument */
				$sqlstring = "select a.* from observations a left join instrument_items b on a.instrumentitem_id = b.instrumentitem_id where a.enrollment_id = ? and b.instrument_id = ?";
				$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
				mysqli_stmt_bind_param($stmt, 'ii', $enrollmentRowID, $instrumentId);
				$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentRowID, $instrumentId]);
				mysqli_stmt_close($stmt);
				$completedates = array();
				$raters = array();
				if (mysqli_num_rows($result) > 0) {
					while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
						$d['Name'] = $row['observation_name'];
						$d['Notes'] = $row['observation_notes'];
						$d['Instrument'] = $row['observation_instrument'];
						$d['Description'] = $row['observation_desc'];
						$d['Value'] = $row['observation_value'];
						$d['Startdate'] = $row['observation_startdate'];
						$d['Duration'] = $row['observation_duration'];
						$d['Rater'] = $row['observation_rater'];
						$data[] = $d;

						$collectedSet[strtolower(trim($row['observation_name']))] = true;
						if ((int)substr((string)$row['observation_startdate'], 0, 4) > 0)   /* the date can be unknown */
							$completedates[] = date('M j, Y', strtotime($row['observation_startdate']));
						$raters[] = $row['observation_rater'];
					}
					$completedDate = htmlspecialchars(implode2(',', array_unique($completedates)));
					$completedBy = implode2(',', array_unique($raters));
				}

				/* calculate per-item completion */
				$totalItems = count($expectedItems);
				foreach ($expectedItems as $ename) {
					if (isset($collectedSet[strtolower(trim($ename))])) {
						$completedItems++;
					}
				}
				$pct = $totalItems > 0 ? round($completedItems / $totalItems * 100) : 0;
				$isComplete = ($totalItems > 0) && ($completedItems === $totalItems);
			}
		}
		?>
		<tr>
			<td><?=htmlspecialchars($item['itemName'] ?? '')?></td>
			<td>
				Instrument <i class="ui list icon right floated" style="cursor:pointer" onclick="$('#item-modal-<?=$itemRowID?>').modal('show')"></i>
			</td>
			<td><?=$completedDate?></td>
			<td><?=htmlspecialchars($completedBy ?? '')?></td>
			<? if ($totalItems > 0) { ?>
			<td style="cursor:pointer; text-decoration: underline dotted blue" onclick="$('#instrument-progress-modal-<?=$itemRowID?>').modal('show')">
				<?=$pct?>% (<?=$completedItems?>/<?=$totalItems?> items)
				<? DisplayInstrumentProgressModal($expectedItems, $collectedSet, $item); ?>
			</td>
			<? } else { ?>
			<td></td>
			<? } ?>
			<td>
				<? if ($isComplete) { ?>
				<i class='green check circle icon'></i>
				<? } else { ?>
				<i class='grey circle outline icon'></i>
				<? } ?>
				<!-- modal dialog, needs to be within a <td> element -->
				<? DisplayItemModal($item); ?>
			</td>
		</tr>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayChecklistItemIntervention --- */
	/* -------------------------------------------- */
	/**
		Items come from the interventions table
		- The table will display a checkmark for complete, if the variables in the interventions table match the mapped_names
	*/
	function DisplayChecklistItemIntervention($item) {
		$enrollmentRowID = (int)$item['enrollmentRowID'];
		$itemRowID = (int)$item['itemRowID'];
		$completedDate = '';
		$completedBy = '';
		$isComplete = false;
		$data = array();
		$descs = array();
		$completedates = array();
		$raters = array();

		/* get the mapped names */
		[$interventions, $logic] = GetMappedNameList($item['mappedName']);
		
		if ($logic == "OR") {
			$intPlaceholders = implode(',', array_fill(0, count($interventions), '?')); /* create list of ?,?,? bound parameter placeholders */
			$sqlstring = "select * from interventions where enrollment_id = ? and intervention_name in ($intPlaceholders)";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			$types = 'i' . str_repeat('s', count($interventions)); /* create the list of bound datatypes (iiisss, etc) */
			$params = array_merge([$enrollmentRowID], $interventions); /* merge the values into a single array for SQL debugging later */
		}
		else {
			foreach ($interventions as $intv) {
				$descs[] = "intervention_name = ?";
			}
			$intPlaceholders = implode(' AND ', $descs);
			$sqlstring = "select * from interventions where enrollment_id = ? and ($intPlaceholders)";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			$types = 'i' . str_repeat('s', count($interventions));
			$params = array_merge([$enrollmentRowID], $interventions);
		}

		mysqli_stmt_bind_param($stmt, $types, ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);
		$data = array();
		if (mysqli_num_rows($result) > 0) {
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				/* collect the found data */
				$d['Name'] = $row['intervention_name'];
				$d['Notes'] = $row['notes'];
				$d['Description'] = $row['dosedesc'];
				$d['Value'] = $row['doseamount'];
				$d['Startdate'] = $row['startdate'];
				$d['Rater'] = $row['rater'];
				$data[] = $d;

				/* quick displayed info */
				$completedates[] = date('M j, Y', strtotime($row['startdate']));
				$raters[] = $row['rater'];
			}
			$completedDate = htmlspecialchars(implode2(',', array_unique($completedates)));
			$completedBy = implode2(',',array_unique($raters));
			$isComplete = true;
		}
		else {
			$isComplete = false;
		}
		?>
		<tr>
			<td><?=htmlspecialchars($item['itemName'] ?? '')?></td>
			<td>
				Intervention <i class="ui list icon right floated" style="cursor:pointer" onclick="$('#item-modal-<?=$itemRowID?>').modal('show')"></i>
			</td>
			<td><?=$completedDate?></td>
			<td><?=htmlspecialchars($completedBy ?? '')?></td>
			<? if (count($data) > 0) { ?>
			<td style="cursor:pointer; text-decoration: underline dotted blue" onclick="$('#found-data-modal-<?=$itemRowID?>').modal('show')">
				<?=count($data)?> interventions
				<? DisplayFoundNonImagingModal($data, $item); ?>
			</td>
			<? } else { ?>
			<td></td>
			<? } ?>
			<td>
				<? if ($isComplete) { ?>
				<i class='green check circle icon'></i>
				<? } else { ?>
				<i class='grey circle outline icon'></i>
				<? } ?>
				<!-- modal dialog, needs to be within a <td> element -->
				<? DisplayItemModal($item); ?>
			</td>
		</tr>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayChecklistItemDiagnosis ------ */
	/* -------------------------------------------- */
	/**
		Items come from the diagnosis table
	*/
	function DisplayChecklistItemDiagnosis($item) {
		$enrollmentRowID = (int)$item['enrollmentRowID'];
		$itemRowID = (int)$item['itemRowID'];
		$completedDate = '';
		$completedBy = '';
		$isComplete = false;
		$data = array();
		$descs = array();
		$completedates = array();
		$raters = array();

		$completedDate = '';
		$completedBy = '';
		$isComplete = false;
		$data = array();

		/* check for manual override in enrollment_checklist */
		$sqlstring = "select * from enrollment_checklist where enrollment_id = ? and projectchecklist_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $enrollmentRowID, $itemRowID);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentRowID, $itemRowID]);
		mysqli_stmt_close($stmt);
		if (mysqli_num_rows($result) > 0) {
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			$isComplete = (bool)$row['iscomplete'];
			$completedDate = $row['date_completed'];
			$completedBy = $row['completedby'];
		}
		else {
			/* check the diagnosis table */
			$sqlstring = "select a.diagnosis_id, b.icd10_code, b.icd10_longdesc, date_format(a.start_date, '%Y-%m-%d') start_date, date_format(a.end_date, '%Y-%m-%d') end_date from diagnosis a left join icd10 b on a.icd10_id = b.icd10_id where a.enrollment_id = ? order by b.icd10_code";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $enrollmentRowID);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentRowID]);
			mysqli_stmt_close($stmt);
			if (mysqli_num_rows($result) > 0) {
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					$d['Code'] = $row['icd10_code'];
					$d['Description'] = $row['icd10_longdesc'];
					$d['StartDate'] = $row['start_date'];
					$d['EndDate'] = $row['end_date'];
					$data[] = $d;
				}
				$isComplete = true;
			}
		}
		?>
		<tr>
			<td><?=htmlspecialchars($item['itemName'] ?? '')?></td>
			<td>
				Diagnosis <i class="ui list icon right floated" style="cursor:pointer" onclick="$('#item-modal-<?=$itemRowID?>').modal('show')"></i>
			</td>
			<td><?=$completedDate?></td>
			<td><?=htmlspecialchars($completedBy ?? '')?></td>
			<? if (count($data) > 0) { ?>
			<td style="cursor:pointer; text-decoration: underline dotted blue" onclick="$('#found-data-modal-<?=$itemRowID?>').modal('show')">
				<?=count($data)?> diagnoses
				<? DisplayFoundDiagnosisModal($data, $item); ?>
			</td>
			<? } else { ?>
			<td></td>
			<? } ?>
			<td>
				<? if ($isComplete) { ?>
				<i class='green check circle icon'></i>
				<? } else { ?>
				<i class='grey circle outline icon'></i>
				<? } ?>
				<!-- modal dialog, needs to be within a <td> element -->
				<? DisplayItemModal($item); ?>
			</td>
		</tr>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayChecklistItemDefault -------- */
	/* -------------------------------------------- */
	/**
		Items come from the interventions table
	*/
	function DisplayChecklistItemDefault($item) {
		/* unknown checklist item type */
		$enrollmentRowID = (int)$item['enrollmentRowID'];
		$itemRowID = (int)$item['itemRowID'];
		$completedDate = '';
		$completedBy = '';
		$isComplete = false;
		$data = array();
		$descs = array();
		$completedates = array();
		$raters = array();
		//$item['itemOrder']
		//$item['itemName']
		//$item['itemDesc']
		//$item['itemType']
		//$item['imagingModality']
		//$item['mappedName']
		//$item['expectedCount']

		/* unknown types can only be marked complete manually, in the enrollment_checklist table */
		$sqlstring = "select * from enrollment_checklist where enrollment_id = ? and projectchecklist_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $enrollmentRowID, $itemRowID);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentRowID, $itemRowID]);
		mysqli_stmt_close($stmt);
		if ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$isComplete = (bool)$row['iscomplete'];
			$completedDate = $row['date_completed'];
			$completedBy = $row['completedby'];
		}
		
		?>
			<tr>
				<td><?=htmlspecialchars($item['itemName'] ?? '')?></td>
				<td><?=htmlspecialchars($item['itemType'] ?? '')?> (unknown) <i class="checklist-html-tooltip ui list icon right floated" data-html="<?=BuildItemTooltip($item)?>"></i></td>
				<td><?=htmlspecialchars($completedDate ?? '')?></td>
				<td><?=htmlspecialchars($completedBy ?? '')?></td>
				<td></td>
				<td><?=ChecklistToggle($item, $isComplete)?></td>
			</tr>
		<?
	}
	
?>


<? include("footer.php") ?>
