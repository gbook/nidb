<?
 // ------------------------------------------------------------------------------
 // NiDB packages.php
 // Copyright (C) 2004 - 2023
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

	/* maximum number of observation rows listed in the Observations tab of a package. The tab's
	   total count is always accurate; only the listing is capped, because every listed row is
	   emitted into the page as javascript */
	define("OBSERVATION_DISPLAY_LIMIT", 5000);

	session_start();
	ob_start(); /* buffer output so POST/Redirect/GET (a header('Location') redirect) works despite the HTML rendered below */

	/* JSON endpoint: per-subject observation counts for the Subjects & Data tab. Counting joins
	   every package observation to its enrollment, which is slow on a package with ~1M
	   observations, so the subjects grid fetches the counts after the page has loaded. Handled
	   here, before any HTML is written. The functions it calls are defined further down this file */
	if (($_GET['action'] ?? '') == "subjectobservationcounts") {
		require "functions.php";
		require "includes_php.php"; /* login check */

		/* release the session lock, otherwise the user can't load any other page until the count finishes */
		session_write_close();

		ob_clean();
		header("Content-Type: application/json");
		$packageid = (int)($_GET['packageid'] ?? 0);
		if (!UserPermissionAllowed('PACKAGES') || !UserOwnsPackage($packageid)) {
			http_response_code(403);
			echo json_encode(array("error" => "Package does not exist, or you do not have permission to access it"));
			exit(0);
		}
		/* enrollment_id => count. Cast to object so an empty result is {} rather than [] */
		echo json_encode((object)GetPackageSubjectObservationCounts($packageid));
		exit(0);
	}

?>
<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB - Packages</title>
	</head>
<body>
	<div id="wrapper">
<?
	$timestart = microtime(true);

	require "functions.php";
	require "includes_php.php";
	require "includes_html.php";
	require "menu.php";
	RequireUserPermission('PACKAGES', "packages"); /* user permission; admins bypass. Also removes access to the user's existing packages */

	//PrintVariable($_POST);
	//PrintVariable($_GET);

	/* ----- setup variables ----- */

	/* Every action that changes state must arrive by POST and carry this session's CSRF token, so
	   a third-party page cannot make a logged-in browser perform them. All of these are posted from
	   a form that emits CSRFTokenField(). GetSafeAction() returns "" (and shows an error) for a
	   mutating action that fails either check, which falls through to the package list below.

	   "displaypackage" is deliberately NOT in this list. It is a read view reached by a normal
	   link, and requiring a token would break navigation. It does perform an idempotent alternate-
	   UID backfill, which is a write on a read path, but not one worth forging. */
	$mutatingactions = array("addpackage", "updatepackage", "addobjectstopackage", "removeobject", "splitmodality", "deletepackage", "export", "exportpublic", "prunepackage");
	$action = GetSafeAction($mutatingactions);
	$packageid = (int)GetVariable("packageid");
	$packagename = GetVariable("packagename");
	$packagedesc = GetVariable("packagedesc");
	$packageformat = GetVariable("packageformat");
	$subjectdirformat = GetVariable("subjectdirformat");
	$studydirformat = GetVariable("studydirformat");
	$seriesdirformat = GetVariable("seriesdirformat");
	$readme = GetVariable("readme");
	$notes = GetVariable("notes");
	$license = GetVariable("license");
	$changes = GetVariable("changes");

	$analysisids = GetVariable("analysisids");
	$datadictionaryids = GetVariable("datadictionaryids");
	$enrollmentids = GetVariable("enrollmentids");
	$experimentids = GetVariable("experimentids");
	$includeanalysis = GetVariable("includeanalysis");
	$includeexperiments = GetVariable("includeexperiments");
	$includeinterventions = GetVariable("includeinterventions");
	$includeobservations = GetVariable("includeobservations");
	$includepipelines = GetVariable("includepipelines");
	$includeseries = GetVariable("includeseries");
	$interventionids = GetVariable("interventionids");
	$modality = GetVariable("modality");
	$objectids = GetVariable("objectids");
	/* comma-separated list of package_* row ids to remove - digits and commas only */
	$objectIDsToDelete = preg_replace('/[^0-9,]/', '', (string)GetVariable("objectidstodelete"));
	$objecttype = GetVariable("objecttype");
	$observationids = GetVariable("observationids");
	$pipelineids = GetVariable("pipelineids");
	$seriesid = GetVariable("seriesid"); /* from the search page this variable is 'seriesid', but will contain multiple values */
	$seriesids = GetVariable("seriesids");
	$studyids = GetVariable("studyids");
	$subjectids = GetVariable("subjectids");

	/* these are comma-separated lists of integer IDs — strip anything that isn't a digit or comma
	   so they are safe to use directly in SQL "in (...)" clauses and when exploded into arrays */
	$analysisidstr = preg_replace('/[^0-9,]/', '', (string)GetVariable("analysisidstr"));
	$datadictionaryidstr = preg_replace('/[^0-9,]/', '', (string)GetVariable("datadictionaryidstr"));
	$enrollmentidstr = preg_replace('/[^0-9,]/', '', (string)GetVariable("enrollmentidstr"));
	$experimentidstr = preg_replace('/[^0-9,]/', '', (string)GetVariable("experimentidstr"));
	$interventionidstr = preg_replace('/[^0-9,]/', '', (string)GetVariable("interventionidstr"));
	$objectidstr = preg_replace('/[^0-9,]/', '', (string)GetVariable("objectidstr"));
	$observationidstr = preg_replace('/[^0-9,]/', '', (string)GetVariable("observationidstr"));
	$pipelineidstr = preg_replace('/[^0-9,]/', '', (string)GetVariable("pipelineidstr"));
	$studyidstr = preg_replace('/[^0-9,]/', '', (string)GetVariable("studyidstr"));
	$subjectidstr = preg_replace('/[^0-9,]/', '', (string)GetVariable("subjectidstr"));

	/* seriesidstr is the exception: it is NOT a list of plain integers. Series are identified
	   by modality and ID together, in the form "mr-77,ct-1102" (see DisplayFormSeries), because
	   each modality keeps its own <modality>_series table with its own ID sequence. Stripping
	   non-digits here would silently discard the modality prefix, so validate the format of
	   each entry instead and drop any entry that doesn't match */
	$seriesidtokens = array();
	foreach (explode(",", (string)GetVariable("seriesidstr")) as $seriesidtoken) {
		$seriesidtoken = strtolower(trim($seriesidtoken));
		if (preg_match('/^[a-z]+-[0-9]+$/', $seriesidtoken))
			$seriesidtokens[] = $seriesidtoken;
	}
	$seriesidstr = implode(",", $seriesidtokens);


	/* convert comma-separated strings to arrays */
	if (strlen(trim($analysisidstr)) > 0) { $analysisids = explode(",", str_replace(" ","", trim($analysisidstr))); }
	if (strlen(trim($datadictionaryidstr)) > 0) { $datadictionaryids = explode(",", str_replace(" ","", trim($datadictionaryidstr))); }
	if (strlen(trim($enrollmentidstr)) > 0) { $enrollmentids = explode(",", str_replace(" ","", trim($enrollmentidstr))); }
	if (strlen(trim($experimentidstr)) > 0) { $experimentids = explode(",", str_replace(" ","", trim($experimentidstr))); }
	if (strlen(trim($interventionidstr)) > 0) { $interventionids = explode(",", str_replace(" ","", trim($interventionidstr))); }
	if (strlen(trim($objectidstr)) > 0) { $objectids = explode(",", str_replace(" ","", trim($objectidstr))); }
	if (strlen(trim($observationidstr)) > 0) { $observationids = explode(",", str_replace(" ","", trim($observationidstr))); }
	if (strlen(trim($pipelineidstr)) > 0) { $pipelineids = explode(",", str_replace(" ","", trim($pipelineidstr))); }
	if (strlen(trim($seriesidstr)) > 0) { $seriesids = explode(",", str_replace(" ","", trim($seriesidstr))); }
	if (strlen(trim($studyidstr)) > 0) { $studyids = explode(",", str_replace(" ","", trim($studyidstr))); }
	if (strlen(trim($subjectidstr)) > 0) { $subjectids = explode(",", str_replace(" ","", trim($subjectidstr))); }
	
	if (is_null($seriesids))
		$seriesids = array();
	if (is_null($seriesid))
		$seriesid = array();

	if (count((array)$seriesids) > 0)
		$objectids = $seriesids;
	if (count((array)$seriesid) > 0)
		$objectids = $seriesid;
	if (trim($objectIDsToDelete) != "") {
		$objectids = explode(",", $objectIDsToDelete);
	}
	
	?>
	<div class="ui text container">
		<div class="ui yellow message" align="center" id="pageloading">
			<h2 class="ui header">
				<em data-emoji=":chipmunk:" class="loading"></em> Working...
			</h2>
		</div>
	</div>
	<script>
		$(document).ready(function(){
			$('#pageloading').hide();
		});
	</script>
	<?
	
	/* determine action */

	/* Every action that operates on an existing package is checked here, in one place, so that no
	   individual function below can be reached with another user's package id. Actions that do not
	   reference an existing package (addform, addpackage, addobject) are not in this list */
	$packageactions = array("editform", "updatepackage", "displaypackage", "addobjectstopackage", "removeobject", "splitmodality", "deletepackage", "export", "exportpublic", "prunepackage");

	/* the CSRF/POST check already happened in GetSafeAction() above, so an unverified request
	   never reaches the ownership query */
	if ((in_array($action, $packageactions)) && (!UserOwnsPackage($packageid))) {
		Error("Package [$packageid] does not exist, or you do not have permission to access it");
		DisplayPackageList();
	}
	else {
		/* mutating actions use POST/Redirect/GET: run the handler, stash its message, then
		   redirect to a GET so a refresh/Back doesn't re-submit the form */
		switch ($action) {
			case 'editform':
				DisplayPackageForm($packageid, "edit");
				break;
			case 'addform':
				DisplayPackageForm($packageid, "add");
				break;
			case 'displaypackage':
				DisplayPackage($packageid);
				break;
			case 'addobject':
				/* analysis.php posts its checked analyses as analysisids[] rather than objectids[] */
				if (($objecttype == "analysis") && (count(CleanIDs($objectids)) < 1))
					$objectids = $analysisids;
				AddObjectForm($objecttype, $objectids, $modality);
				break;
			case 'updatepackage':
				ob_start();
				UpdatePackage($packageid,$packagename,$packagedesc,$packageformat,$subjectdirformat,$studydirformat,$seriesdirformat,$readme,$notes,$license,$changes);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("packages.php");
				break;
			case 'addpackage':
				ob_start();
				AddPackage($packagename,$packagedesc,$packageformat,$subjectdirformat,$studydirformat,$seriesdirformat,$readme,$notes,$license,$changes);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("packages.php");
				break;
			case 'addobjectstopackage':
				ob_start();
				AddObjectsToPackage($packageid, $enrollmentids, $seriesids, $experimentids, $analysisids, $pipelineids, $interventionids, $observationids, $includeseries, $includeinterventions, $includeobservations, $includeexperiments, $includeanalysis, $includepipelines, $studyids);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("packages.php?action=displaypackage&packageid=$packageid");
				break;
			case 'removeobject':
				ob_start();
				RemoveObject($packageid, $objecttype, $objectids);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("packages.php?action=displaypackage&packageid=$packageid");
				break;
			case 'splitmodality':
				ob_start();
				SplitPackageByModality($packageid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("packages.php");
				break;
			case 'deletepackage':
				ob_start();
				DeletePackage($packageid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("packages.php");
				break;
			case 'prunepackage':
				ob_start();
				PrunePackage($packageid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("packages.php?action=displaypackage&packageid=$packageid");
				break;
			case 'export':
				ob_start();
				ExportPackage($packageid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("packages.php?action=displaypackage&packageid=$packageid");
				break;
			case 'exportpublic':
				ob_start();
				ExportPackage($packageid, GetVariable("publicdatasetid"), GetVariable("publicdownloadname"), GetVariable("publicdownloaddesc"));
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("packages.php?action=displaypackage&packageid=$packageid");
				break;
			default:
				DisplayPackageList();
		}
	}

	//PrintVariable($GLOBALS['t']);
	
	/* ------------------------------------ functions ------------------------------------ */

	/* -------------------------------------------- */
	/* ------- UserOwnsPackage -------------------- */
	/* -------------------------------------------- */
	/* returns true if the current user is allowed to act on this package. Admins may act on any
	   package, which matches how DisplayPackageList() decides what to show */
	function UserOwnsPackage($packageid) {

		$packageid = (int)$packageid;
		if ($packageid < 1)
			return false;

		/* not $_SESSION['isadmin']: login stored it as the string "true"/"false", and both are truthy (N69) */
		if (IsAdminUser())
			return true;

		$sqlstring = "select package_id from packages where package_id = ? and user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		$params = array($packageid, (int)$_SESSION['userid']);
		mysqli_stmt_bind_param($stmt, 'ii', ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		$owns = (($result) && (mysqli_num_rows($result) > 0));
		mysqli_stmt_close($stmt);

		return $owns;
	}


	/* -------------------------------------------- */
	/* ------- CleanIDs --------------------------- */
	/* -------------------------------------------- */
	/* reduce an array, comma-separated string, or single value of IDs to a de-duplicated list of
	   positive integers. Anything that is not a positive integer is dropped */
	function CleanIDs($ids) {
		if (!is_array($ids))
			$ids = explode(",", (string)$ids);

		$clean = array();
		foreach ($ids as $id) {
			if (is_array($id))
				continue;
			$id = (int)trim((string)$id);
			if ($id > 0)
				$clean[$id] = $id;
		}
		return array_values($clean);
	}


	/* -------------------------------------------- */
	/* ------- InPlaceholders --------------------- */
	/* -------------------------------------------- */
	/* "?,?,?" for an "in (...)" clause with one bound parameter per item */
	function InPlaceholders($items) {
		return implode(",", array_fill(0, count($items), "?"));
	}


	/* -------------------------------------------- */
	/* ------- PkgQuery --------------------------- */
	/* -------------------------------------------- */
	/* prepare, bind, and run a query. Parameter types are taken from the PHP type of each value
	   (int -> 'i', anything else -> 's'), so cast IDs to int before passing them. Returns the
	   result set for a select (null/false otherwise). $affected receives the number of rows
	   changed by an insert/update/delete, and $insertid the auto-increment ID of an insert */
	function PkgQuery($sqlstring, $params, $line, &$affected = null, &$insertid = null) {
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		if (($stmt) && (count($params) > 0)) {
			$types = "";
			foreach ($params as $param)
				$types .= is_int($param) ? 'i' : 's';
			mysqli_stmt_bind_param($stmt, $types, ...$params);
		}
		$result = MySQLiBoundQuery($stmt, __FILE__, $line, $sqlstring, $params);
		$affected = 0;
		$insertid = 0;
		if ($stmt) {
			$affected = mysqli_stmt_affected_rows($stmt);
			$insertid = mysqli_stmt_insert_id($stmt);
			mysqli_stmt_close($stmt);
		}
		return $result;
	}


	/* -------------------------------------------- */
	/* ------- IsSeriesModality ------------------- */
	/* -------------------------------------------- */
	/* true if $modality names an existing <modality>_series table. A modality becomes part of a
	   table name in several queries here, and table names cannot be bound, so it must pass this
	   check (against the actual table list) before it is interpolated */
	function IsSeriesModality($modality) {
		static $validmodalities = null;

		if (is_null($validmodalities)) {
			$validmodalities = array();
			$result = PkgQuery("select table_name 'tablename' from information_schema.tables where table_schema = database() and table_name like '%\_series'", array(), __LINE__);
			while (($result) && ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))) {
				$tablename = strtolower($row['tablename']);
				$validmodalities[substr($tablename, 0, strlen($tablename) - strlen("_series"))] = true;
			}
		}

		return ((is_string($modality)) && (preg_match('/^[a-z]+$/', $modality)) && (isset($validmodalities[$modality])));
	}


	/* -------------------------------------------- */
	/* ------- SeriesTableHasColumn --------------- */
	/* -------------------------------------------- */
	/* true if the <modality>_series table has this column. The series tables don't all share the
	   same columns (numfiles, for one). Every series table's columns are read in one query and cached */
	function SeriesTableHasColumn($modality, $column) {
		static $columns = null;

		if (is_null($columns)) {
			$columns = array();
			$result = PkgQuery("select table_name 'tablename', column_name 'columnname' from information_schema.columns where table_schema = database() and table_name like '%\_series'", array(), __LINE__);
			while (($result) && ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))) {
				$columns[strtolower($row['tablename'])][strtolower($row['columnname'])] = true;
			}
		}

		return isset($columns[strtolower($modality . "_series")][strtolower($column)]);
	}


	/* -------------------------------------------- */
	/* ------- FilterViewableData ----------------- */
	/* -------------------------------------------- */
	/* Keep only the IDs of raw data in projects where the current user has View Data. Putting data
	   in a package copies it out of NiDB on export, so it needs the same permission as viewing it.
	   Raw data is enrollments, studies, series, observations, and interventions. Analyses, pipelines,
	   and experiments are not restricted (see doc/permissions.md), so other types pass through.
	   $numskipped receives the number of IDs dropped, including IDs that don't exist */
	function FilterViewableData($objecttype, $ids, $modality, &$numskipped) {
		$ids = CleanIDs($ids);
		$numskipped = 0;
		if (count($ids) < 1)
			return array();

		/* each query returns the object's ID and the project it belongs to */
		switch ($objecttype) {
			case "enrollment":
				$sqlstring = "select enrollment_id 'id', project_id from enrollment where enrollment_id in (" . InPlaceholders($ids) . ")";
				break;
			case "study":
				$sqlstring = "select a.study_id 'id', b.project_id from studies a inner join enrollment b on a.enrollment_id = b.enrollment_id where a.study_id in (" . InPlaceholders($ids) . ")";
				break;
			case "series":
				/* the modality names the <modality>_series table, and table names cannot be bound */
				$modality = strtolower(trim((string)$modality));
				if ($modality == "mrseries") { $modality = "mr"; }
				if (!IsSeriesModality($modality)) {
					$numskipped = count($ids);
					return array();
				}
				$sqlstring = "select a.$modality" . "series_id 'id', c.project_id from $modality" . "_series a inner join studies b on a.study_id = b.study_id inner join enrollment c on b.enrollment_id = c.enrollment_id where a.$modality" . "series_id in (" . InPlaceholders($ids) . ")";
				break;
			case "observation":
				$sqlstring = "select a.observation_id 'id', b.project_id from observations a inner join enrollment b on a.enrollment_id = b.enrollment_id where a.observation_id in (" . InPlaceholders($ids) . ")";
				break;
			case "intervention":
				$sqlstring = "select a.intervention_id 'id', b.project_id from interventions a inner join enrollment b on a.enrollment_id = b.enrollment_id where a.intervention_id in (" . InPlaceholders($ids) . ")";
				break;
			default:
				return $ids;
		}

		$projectbyid = array();
		$result = PkgQuery($sqlstring, $ids, __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$projectbyid[(int)$row['id']] = (int)$row['project_id'];
		}

		/* GetPerm() with a project ID of 0 means "any project", so an object without a project
		   is never viewable */
		$perms = GetCurrentUserProjectPermissions(array_values(array_unique($projectbyid)));
		$viewable = array();
		foreach ($ids as $id) {
			$projectid = $projectbyid[$id] ?? 0;
			if (($projectid > 0) && (GetPerm($perms, 'viewdata', $projectid)))
				$viewable[] = $id;
		}

		$numskipped = count($ids) - count($viewable);
		return $viewable;
	}


	/* -------------------------------------------- */
	/* ------- MarkTime --------------------------- */
	/* -------------------------------------------- */
	function MarkTime($msg) {
		$time = number_format((microtime(true) - $GLOBALS['timestart']), 3);
		$GLOBALS['t'][][$msg] = $time;
	}


	/* -------------------------------------------- */
	/* ------- AddObjectForm ---------------------- */
	/* -------------------------------------------- */
	function AddObjectForm($objecttype, $objectids, $modality) {

		/* every object type is identified by integer IDs; drop anything else */
		$objectids = CleanIDs($objectids);
		if (count($objectids) < 1) {
			Error("List of objectids was blank");
			return;
		}

		/* a package holds enrollments (a subject in a project), not subjects. So adding a subject
		   means adding its enrollments: convert the subject IDs to the enrollments of active
		   subjects, then continue as an enrollment add, which filters them by View Data below */
		if ($objecttype == "subject") {
			$subjectids = $objectids;
			$objectids = array();
			$sqlstring = "select a.enrollment_id from enrollment a inner join subjects b on a.subject_id = b.subject_id where a.subject_id in (" . InPlaceholders($subjectids) . ") and b.isactive = 1";
			$result = PkgQuery($sqlstring, $subjectids, __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$objectids[] = (int)$row['enrollment_id'];
			}
			$objecttype = "enrollment";
			if (count($objectids) < 1) {
				Error("The selected subjects don't exist, are deleted, or are not enrolled in any project");
				return;
			}
		}

		/* raw data can only be packaged from projects where the user has View Data. Everything the
		   add forms list (studies, series, observations, interventions) is found through these
		   starting objects and belongs to the same enrollment, so filtering here covers the form */
		$objectids = FilterViewableData($objecttype, $objectids, $modality, $numskipped);
		if ($numskipped > 0)
			Warning("$numskipped " . htmlspecialchars((string)$objecttype) . " object(s) not shown. They don't exist, or you don't have View Data permission on their project.");
		if (count($objectids) < 1) {
			Error("None of the selected objects can be added to a package");
			return;
		}

		switch ($objecttype) {
			case "enrollment":
				DisplayAddEnrollmentForm($objectids);
				break;
			/* "subject" was converted to "enrollment" above */
			case "study":
				DisplayAddStudyForm($objectids);
				break;
			case "series":
				DisplayAddSeriesForm($objectids, $modality);
				break;
			case "experiment":
				DisplayAddExperimentForm($objectids);
				break;
			case "pipeline":
				DisplayAddPipelineForm($objectids);
				break;
			case "analysis":
				DisplayAddAnalysisForm($objectids);
				break;
			case "datadictionary":
				DisplayAddDataDictionaryForm($objectids);
				break;
		}
	}

	/* -------------------------------------------- */
	/* ------- GetStudyAnalyses ------------------- */
	/* -------------------------------------------- */
	/* returns array(analysisids, pipelineids) for the finished analyses of these studies */
	function GetStudyAnalyses($studyids) {
		$analysisids = array();
		$pipelineids = array();

		/* an empty "in ()" is a SQL syntax error */
		$studyids = CleanIDs($studyids);
		if (count($studyids) > 0) {
			$sqlstring = "select analysis_id, pipeline_id from analysis where study_id in (" . InPlaceholders($studyids) . ") and analysis_status in ('complete', 'error','rerunresults')";
			$result = PkgQuery($sqlstring, $studyids, __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$analysisids[] = (int)$row['analysis_id'];
				$pipelineids[] = (int)$row['pipeline_id'];
			}
		}

		return array(array_values(array_unique($analysisids)), array_values(array_unique($pipelineids)));
	}


	/* -------------------------------------------- */
	/* ------- GetMappedExperiments --------------- */
	/* -------------------------------------------- */
	/* map each [modality][protocol]['projectid'] to the experiments attached to it */
	function GetMappedExperiments($experimentmapping) {
		$experimentids = array();

		foreach ($experimentmapping as $modalitykey => $modalityvalue) {
			foreach ($modalityvalue as $seriesdesc => $value) {
				$sqlstring = "select experiment_id from experiment_mapping where project_id = ? and protocolname = ? and modality = ?";
				$result = PkgQuery($sqlstring, array((int)$value['projectid'], (string)$seriesdesc, (string)$modalitykey), __LINE__);
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					$experimentids[] = (int)$row['experiment_id'];
				}
			}
		}

		return array_values(array_unique($experimentids));
	}


	/* -------------------------------------------- */
	/* ------- DisplayAddEnrollmentForm ----------- */
	/* -------------------------------------------- */
	function DisplayAddEnrollmentForm($enrollmentids) {

		$enrollmentids = CleanIDs($enrollmentids);
		if (count($enrollmentids) < 1) {
			Error("0 subjectids passed into function");
			return;
		}
		$studyids = array();
		$seriesids = array();
		$experimentmapping = array();

		/* get all series from this enrollment */
		$sqlstring = "select * from studies a left join enrollment b on a.enrollment_id = b.enrollment_id left join subjects c on b.subject_id = c.subject_id where a.enrollment_id in (" . InPlaceholders($enrollmentids) . ")";
		$result = PkgQuery($sqlstring, $enrollmentids, __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$studyids[] = (int)$row['study_id'];
			$studyid = (int)$row['study_id'];
			$projectid = (int)$row['project_id'];

			$modality = strtolower(trim($row['study_modality'] ?? ''));
			if ($modality == "mrseries") { $modality = "mr"; }

			/* a study with a blank/invalid modality has no <modality>_series table -- building the
			   query anyway yields "_series" and a "Table doesn't exist" error, so skip it. The
			   modality also names a table, so it must be a real series table before interpolating it */
			if (IsSeriesModality($modality)) {
				$sqlstringA = "select * from $modality" . "_series where study_id = ?";
				$resultA = PkgQuery($sqlstringA, array($studyid), __LINE__);
				while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {
					$seriesids[$modality][] = $rowA[$modality . 'series_id'];

					if (trim($rowA['series_desc'] ?? '') == "")
						$seriesdesc = $rowA['series_protocol'];
					else
						$seriesdesc = $rowA['series_desc'];

					$experimentmapping[$modality][$seriesdesc]['projectid'] = $projectid; /* don't make this array unique because multiple mappings could exist for each protocol */
				}
			}
		}
		$studyids = array_unique($studyids);

		list($analysisids, $pipelineids) = GetStudyAnalyses($studyids);
		$experimentids = GetMappedExperiments($experimentmapping);
		
		?>
		
		<div class="ui container">
			<div class="ui raised segment">
				
				<form method="post" action="packages.php">
					<input type="hidden" name="action" value="addobjectstopackage">
					<?=CSRFTokenField()?>
					
					<h2>The following objects will be added to the package</h2>
					<? DisplayFormSubjects($enrollmentids, true); ?>
					
					<h2>Optional related objects</h2>
					<br>
					<? DisplayFormSeries($seriesids, false, "Associated studies will be automatically added"); ?>
					<br>
					<? DisplayFormExperiments($experimentids, false); ?>
					<br>
					<? DisplayFormAnalyses($analysisids, false); ?>
					<br>
					<? DisplayFormPipelines($pipelineids, false); ?>
					<br>
					<? DisplayFormInterventions($enrollmentids, false); ?>
					<br>
					<? DisplayFormObservations($enrollmentids, false); ?>
				
					<br><br>
					<h4 class="ui horizontal divider header">Select Package</h4>
					<div style="text-align: center">
						<? DisplayFormSelectPackage(); ?>
						<br><br>
						<input type="submit" value="Add to existing package" class="ui primary button">
					</div>
				</form>
			</div>
		</div>
		<?
	}
	
	
	/* -------------------------------------------- */
	/* ------- DisplayAddStudyForm ---------------- */
	/* -------------------------------------------- */
	function DisplayAddStudyForm($studyids) {

		$studyids = CleanIDs($studyids);
		if (count($studyids) < 1) {
			Error("No studyids passed into function");
			return;
		}
		$enrollmentids = array();
		$seriesids = array();
		$experimentmapping = array();
		$studieswithseries = array(); /* study_id => true for studies that have at least one series */

		/* get all series from this study */
		$sqlstring = "select * from studies a left join enrollment b on a.enrollment_id = b.enrollment_id left join subjects c on b.subject_id = c.subject_id where a.study_id in (" . InPlaceholders($studyids) . ")";
		$result = PkgQuery($sqlstring, $studyids, __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$enrollmentids[] = (int)$row['enrollment_id'];
			$studyid = (int)$row['study_id'];
			$projectid = (int)$row['project_id'];

			$modality = strtolower(trim($row['study_modality'] ?? ''));
			if ($modality == "mrseries") { $modality = "mr"; }

			/* a study with a blank/invalid modality has no <modality>_series table -- building the
			   query anyway yields "_series" and a "Table doesn't exist" error, so skip it. The
			   modality also names a table, so it must be a real series table before interpolating it */
			if (IsSeriesModality($modality)) {
				$sqlstringA = "select * from $modality" . "_series where study_id = ?";
				$resultA = PkgQuery($sqlstringA, array($studyid), __LINE__);
				while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {
					$seriesids[$modality][] = $rowA[$modality . 'series_id'];
					$studieswithseries[$studyid] = true;

					if (trim($rowA['series_desc'] ?? '') == "")
						$seriesdesc = $rowA['series_protocol'];
					else
						$seriesdesc = $rowA['series_desc'];

					$experimentmapping[$modality][$seriesdesc]['projectid'] = $projectid; /* don't make this array unique because multiple mappings could exist for each protocol */
				}
			}
		}
		$enrollmentids = array_unique($enrollmentids);

		/* a package holds a study only through its series (the exporter builds studies from series),
		   so a study with no series can't be added. Flag those on the form */
		$emptystudyids = array();
		foreach ($studyids as $studyid) {
			if (!isset($studieswithseries[$studyid]))
				$emptystudyids[] = $studyid;
		}

		list($analysisids, $pipelineids) = GetStudyAnalyses($studyids);
		$experimentids = GetMappedExperiments($experimentmapping);
		
		?>
		
		<div class="ui container">
			<div class="ui raised segment">
				
				<form method="post" action="packages.php">
					<input type="hidden" name="action" value="addobjectstopackage">
					<?=CSRFTokenField()?>
					
					<h2>The following objects will be added to the package</h2>
					<? DisplayFormSubjects($enrollmentids, true); ?>
					<br>
					<? if (count($emptystudyids) > 0) { ?>
					<div class="ui warning message">
						<i class="exclamation triangle icon"></i>
						<?=count($emptystudyids)?> of <?=count($studyids)?> studies have no series and will not be added. A package includes a study through its series. They are marked below.
					</div>
					<? } ?>
					<? DisplayFormStudies($studyids, true, $emptystudyids); ?>
					<br>
					<? DisplayFormSeries($seriesids, true); ?>

					<h2>Optional related objects</h2>
					<? DisplayFormExperiments($experimentids, false); ?>
					<br>
					<? DisplayFormAnalyses($analysisids, false); ?>
					<br>
					<? DisplayFormPipelines($pipelineids, false); ?>
					<br>
					<? DisplayFormInterventions($enrollmentids, false); ?>
					<br>
					<? DisplayFormObservations($enrollmentids, false); ?>
				
					<br><br>
					<h4 class="ui horizontal divider header">Select Package</h4>
					<div style="text-align: center">
						<? DisplayFormSelectPackage(); ?>
						<br><br>
						<input type="submit" value="Add to package" class="ui primary button">
					</div>
				</form>
			</div>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayAddSeriesForm --------------- */
	/* -------------------------------------------- */
	function DisplayAddSeriesForm($seriesids, $modality) {

		$seriesids = CleanIDs($seriesids);
		if (count($seriesids) < 1) {
			Error("0 seriesids passed into function");
			return;
		}

		/* the modality names the <modality>_series table, and table names cannot be bound */
		$modality = strtolower(trim((string)$modality));
		if ($modality == "mrseries") { $modality = "mr"; }
		if (!IsSeriesModality($modality)) {
			Error("Invalid modality [" . htmlspecialchars($modality) . "]");
			return;
		}

		$seriesids2 = array();
		$enrollmentids = array();
		$studyids = array();
		$experimentmapping = array();

		/* get subject info. there may be series from multiple subjects in this list */
		$sqlstring = "select * from $modality" . "_series a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.$modality" . "series_id in (" . InPlaceholders($seriesids) . ")";
		$result = PkgQuery($sqlstring, $seriesids, __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$enrollmentids[] = (int)$row['enrollment_id'];
			$studyids[] = (int)$row['study_id'];
			if ($row[$modality . "series_id"] != "")
				$seriesids2[$modality][] = $row[$modality . 'series_id'];

			if (trim($row['series_desc'] ?? '') == "")
				$seriesdesc = $row['series_protocol'];
			else
				$seriesdesc = $row['series_desc'];

			$experimentmapping[$modality][$seriesdesc]['projectid'] = (int)$row['project_id']; /* don't make this array unique because multiple mappings could exist for each protocol */
		}
		$enrollmentids = array_unique($enrollmentids);
		$studyids = array_unique($studyids);

		list($analysisids, $pipelineids) = GetStudyAnalyses($studyids);
		$experimentids = GetMappedExperiments($experimentmapping);
		
		//PrintVariable($seriesids2);
		
		?>
		
		<div class="ui container">
			<div class="ui raised segment">
				
				<form method="post" action="packages.php">
					<input type="hidden" name="action" value="addobjectstopackage">
					<?=CSRFTokenField()?>
					
					<h2>The following objects will be added to the package</h2>
					<? DisplayFormSubjects($enrollmentids, true); ?>
					<br>
					<? DisplayFormStudies($studyids, true); ?>
					<br>
					<? DisplayFormSeries($seriesids2, true); ?>
					
					<h2>Optional related objects</h2>
					<? DisplayFormExperiments($experimentids, false); ?>
					<br>
					<? DisplayFormAnalyses($analysisids, false); ?>
					<br>
					<? DisplayFormPipelines($pipelineids, false); ?>
					<br>
					<? DisplayFormInterventions($enrollmentids, false); ?>
					<br>
					<? DisplayFormObservations($enrollmentids, false); ?>
				
					<br><br>
					<h4 class="ui horizontal divider header">Select Package</h4>
					<div style="text-align: center">
						<? DisplayFormSelectPackage(); ?>
						<br><br>
						<input type="submit" value="Add to package" class="ui primary button">
					</div>
				</form>
			</div>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayAddExperimentForm ----------- */
	/* -------------------------------------------- */
	function DisplayAddExperimentForm($experimentids) {
		?>
		<div class="ui container">
			<div class="ui raised segment">
				
				<form method="post" action="packages.php">
					<input type="hidden" name="action" value="addobjectstopackage">
					<?=CSRFTokenField()?>
					
					<h2>The following objects will be added to the package</h2>
					<? DisplayFormExperiments($experimentids, true); ?>
				
					<br><br>
					<h4 class="ui horizontal divider header">Select Package</h4>
					<div style="text-align: center">
						<? DisplayFormSelectPackage(); ?>
						<br><br>
						<input type="submit" value="Add to package" class="ui primary button">
					</div>
				</form>
			</div>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayAddPipelineForm ------------- */
	/* -------------------------------------------- */
	function DisplayAddPipelineForm($pipelineids) {
		?>
		<div class="ui container">
			<div class="ui raised segment">
				
				<form method="post" action="packages.php">
					<input type="hidden" name="action" value="addobjectstopackage">
					<?=CSRFTokenField()?>
					
					<h2>The following objects will be added to the package</h2>
					<? DisplayFormPipelines($pipelineids, true); ?>
				
					<br><br>
					<h4 class="ui horizontal divider header">Select Package</h4>
					<div style="text-align: center">
						<? DisplayFormSelectPackage(); ?>
						<br><br>
						<input type="submit" value="Add to package" class="ui primary button">
					</div>
				</form>
			</div>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayAddAnalysisForm ------------- */
	/* -------------------------------------------- */
	function DisplayAddAnalysisForm($analysisids) {
		?>
		<div class="ui container">
			<div class="ui raised segment">
				
				<form method="post" action="packages.php">
					<input type="hidden" name="action" value="addobjectstopackage">
					<?=CSRFTokenField()?>
					
					<h2>The following objects will be added to the package</h2>
					<? DisplayFormAnalyses($analysisids, true); ?>
				
					<br><br>
					<h4 class="ui horizontal divider header">Select Package</h4>
					<div style="text-align: center">
						<? DisplayFormSelectPackage(); ?>
						<br><br>
						<input type="submit" value="Add to package" class="ui primary button">
					</div>
				</form>
			</div>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayAddDataDictionaryForm ------- */
	/* -------------------------------------------- */
	function DisplayAddDataDictionaryForm($datadictids) {
		?>
		The following information related to the data dictionary(s) will be added to the package
		
		<pre>
			[*] data dictionary
		</pre>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayFormSelectPackage ----------- */
	/* -------------------------------------------- */
	function DisplayFormSelectPackage() {
		?>
		<select class="ui selection dropdown" name="packageid" required>
			<option value="">Select package...</option>
		<?				
			$sqlstring = "select * from packages where user_id = ?";
			$result = PkgQuery($sqlstring, array((int)$_SESSION['userid']), __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$packageid = $row['package_id'];
				$name = $row['package_name'];
				$desc = $row['package_desc'];
				$createdate = date('M j, Y h:ia',strtotime($row['package_date']));
				?>
				<option value="<?=$packageid?>"><?=htmlspecialchars($name ?? '')?></option>
				<?
			}
		?>
		</select>
		<?
	}


	/* -------------------------------------------------------------------------------------
	    The following functions display a list of objects from the list of input IDs
		Functions display HTML that contains <input> elements to store variables, but
		do not contain any <form> or </form> elements
	   ------------------------------------------------------------------------------------- */

	/* -------------------------------------------- */
	/* ------- DisplayFormSubjects ---------------- */
	/* -------------------------------------------- */
	/* this function expects a list of enrollment IDs */
	function DisplayFormSubjects($enrollmentids, $required) {
		$enrollmentids = CleanIDs($enrollmentids);
		$numsubjects = count((array)$enrollmentids);
		
		if ($required) {
			$checkboxstr = " checked onClick='return false' onKeyDown='return false' ";
			$checkboxreadonly = "read-only";
			$checkboxstate = "checked";
			$labelstr = "will be added";
			$numselected = $numsubjects;
		}
		else {
			$checkboxstr = "";
			$checkboxreadonly = "";
			$checkboxstate = "";
			$labelstr = "selected";
			$numselected = 0;
		}
		
		if (count((array)$enrollmentids) > 0) {
			?>
			<script type="text/javascript">
				$(function() {
					$("#selectallsubjects").click(function() {
						var checked_status = this.checked;
						$(".allsubjects").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
						if (this.checked)
							document.getElementById('includesubjects').checked = true;
					});
				});
				
				function SelectAllSubjects() {
					var checked_status = document.getElementById('includesubjects').checked;
					$(".allsubjects").find("input[type='checkbox']").each(function() {
						this.checked = checked_status;
					});
					CheckSelectedSubjectCount();
				}

				function CheckSelectedSubjectCount(e) {
					var n = document.querySelectorAll('input[type="checkbox"].subjectcheck:checked').length;
					document.getElementById('numsubjectsselected').innerHTML = n;

					if ((e) && (e.checked)) /* e is undefined when called from SelectAll*() */
						document.getElementById('includesubjects').checked = true;
				}
			</script>

			<div class="ui grid">
				<div class="ui four wide column">
					<div class="ui toggle <?=$checkboxreadonly?> checkbox" onChange="SelectAllSubjects()">
						<input type="checkbox" name="includesubjects" id="includesubjects" value="1" <?=$checkboxstate?>>
						<label style="font-size:larger; font-weight: bold">Subjects</label>
					</div>
				</div>
				<div class="ui ten wide column">
					<div class="ui left pointing red label"><span id="numsubjectsselected"><?=$numselected?></span> of <?=$numsubjects?> subjects <?=$labelstr?></div>
				</div>
			</div>

			<div class="ui accordion">
				<div class="title">
					<i class="dropdown icon"></i>
					View subjects
				</div>
				<div class="content">
					<table class="ui very compact table">
						<thead>
							<th><input type="checkbox" id="selectallsubjects" <?=($required ? "checked disabled title='All of these will be added'" : "")?>></th>
							<th>UID</th>
							<th>Sex</th>
							<th>Enrolled project</th>
						</thead>
						<tbody>
						<?
							//PrintVariable($enrollmentids);
							
							if (count($enrollmentids) > 0) {
								//PrintVariable($enrollmentids);
								/* get subject info - there may be series from multiple subjects in this list */
								$sqlstring = "select * from enrollment a left join subjects b on a.subject_id = b.subject_id left join projects c on a.project_id = c.project_id where a.enrollment_id in (" . InPlaceholders($enrollmentids) . ")";
								$result = PkgQuery($sqlstring, $enrollmentids, __LINE__);
								while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
									$enrollmentid = $row['enrollment_id'];
									$uid = $row['uid'];
									$subjectid = $row['subject_id'];
									$sex = $row['sex'];
									$projectname = $row['project_name'];
									
									?>
										<tr>
											<td class="allsubjects"><input type="checkbox" name="enrollmentids[]" value="<?=$enrollmentid?>" <?=$checkboxstr?> class="subjectcheck" onClick="CheckSelectedSubjectCount(this);"></td>
											<td><a href="subjects.php?id=<?=$subjectid?>"><?=htmlspecialchars($uid ?? '')?></a></td>
											<td><?=htmlspecialchars($sex ?? '')?></td>
											<td><?=htmlspecialchars($projectname ?? '')?></td>
										</tr>
									<?
								}
							}
							else {
								?>
								<tr>
									<td colspan="4">No enrollments found</td>
								</tr>
								<?
							}
						?>
						</tbody>
					</table>
				</div>
			</div>
			<?
		}
		else {
			?>
			<div class="ui toggle read-only checkbox">
				<input type="checkbox" name="includesubjects" value="0">
				<label style="font-size:larger; font-weight: bold">No subjects found</label>
			</div>
			<br>
			<?
		}
	}


	/* -------------------------------------------- */
	/* ------- DisplayFormStudies ----------------- */
	/* -------------------------------------------- */
	/* $emptystudyids are studies with no series. They are listed but marked as not being added,
	   because a package includes a study only through its series */
	function DisplayFormStudies($studyids, $required, $emptystudyids = array()) {

		$studyids = CleanIDs($studyids);
		$numstudies = count((array)$studyids);
		$emptystudies = array_flip(CleanIDs($emptystudyids));

		if ($required) {
			$checkboxstr = " checked onClick='return false' onKeyDown='return false' ";
			$checkboxreadonly = "read-only";
			$checkboxstate = "checked";
			$labelstr = "will be added";
			$numselected = $numstudies - count(array_intersect_key(array_flip($studyids), $emptystudies));
		}
		else {
			$checkboxstr = "";
			$checkboxreadonly = "";
			$checkboxstate = "";
			$labelstr = "selected";
			$numselected = 0;
		}

		if (count((array)$studyids) > 0) {
			?>
			<script type="text/javascript">
				$(function() {
					$("#selectallstudies").click(function() {
						var checked_status = this.checked;
						$(".allstudies").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
						if (this.checked)
							document.getElementById('includestudies').checked = true;
					});
				});
				
				function SelectAllStudies() {
					var checked_status = document.getElementById('includestudies').checked;
					$(".allstudies").find("input[type='checkbox']").each(function() {
						this.checked = checked_status;
					});
					CheckSelectedStudyCount();
				}

				function CheckSelectedStudyCount(e) {
					var n = document.querySelectorAll('input[type="checkbox"].studycheck:checked').length;
					document.getElementById('numstudiesselected').innerHTML = n;

					if ((e) && (e.checked)) /* e is undefined when called from SelectAll*() */
						document.getElementById('includestudies').checked = true;
				}
			</script>

			<div class="ui grid">
				<div class="ui four wide column">
					<div class="ui toggle <?=$checkboxreadonly?> checkbox" onChange="SelectAllStudies()">
						<input type="checkbox" name="includestudies" id="includestudies" value="1" <?=$checkboxstate?>>
						<label style="font-size:larger; font-weight: bold">Studies</label>
					</div>
				</div>
				<div class="ui ten wide column">
					<div class="ui left pointing red label"><span id="numstudiesselected"><?=$numselected?></span> of <?=$numstudies?> studies <?=$labelstr?></div>
				</div>
			</div>
			
			<div class="ui accordion">
				<div class="title">
					<i class="dropdown icon"></i>
					View studies
				</div>
				<div class="content">
					<table class="ui very compact table">
						<thead>
							<th><input type="checkbox" id="selectallstudies" <?=($required ? "checked disabled title='All of these will be added'" : "")?>></th>
							<th>Study</th>
							<th>Date</th>
							<th>Visit</th>
						</thead>
						<tbody>
						<?
							/* get subject info. there may be series from multiple subjects in this list */
							$sqlstring = "select * from studies b left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where b.study_id in (" . InPlaceholders($studyids) . ")";
							$result = PkgQuery($sqlstring, $studyids, __LINE__);
							while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
								$uid = $row['uid'];
								$studynum = $row['study_num'];
								$studyid = $row['study_id'];
								$studydate = $row['study_datetime'];
								$visit = $row['study_visit'];
								
								?>
									<tr>
										<td class="allstudies"><input type="checkbox" name="studyids[]" value="<?=$studyid?>" <?=$checkboxstr?> class="studycheck" onClick="CheckSelectedStudyCount(this)"></td>
										<td><a href="studies.php?id=<?=$studyid?>"><?=htmlspecialchars($uid ?? '')?><?=htmlspecialchars($studynum ?? '')?></a>
											<? if (isset($emptystudies[(int)$studyid])) { ?> <span class="ui small orange label">no series, will not be added</span><? } ?>
										</td>
										<td><?=htmlspecialchars($studydate ?? '')?></td>
										<td><?=htmlspecialchars($visit ?? '')?></td>
									</tr>
								<?
							}
						?>
						</tbody>
					</table>
				</div>
			</div>
			<?
		}
		else {
			?>
			<div class="ui toggle read-only checkbox">
				<input type="checkbox" name="includestudies" value="0">
				<label style="font-size:larger; font-weight: bold">No studies found</label>
			</div>
			<br>
			<?
		}
	}


	/* -------------------------------------------- */
	/* ------- DisplayFormSeries ------------------ */
	/* -------------------------------------------- */
	/* seriesids format:
			Array
			(
				[mr] => Array
					(
						[0] => 77
						[1] => 79
					)

			)	
	*/
	function DisplayFormSeries($seriesids, $required, $msg="") {

		/* this function requires the modality-keyed format documented above. Drop anything
		   that isn't a non-empty list of IDs so a malformed/flat array can't fatal here */
		$cleanseriesids = array();
		foreach ((array)$seriesids as $modality => $serieslist) {
			/* the modality key names a table, so it must be a real <modality>_series table */
			if ((!is_array($serieslist)) || (!IsSeriesModality((string)$modality)))
				continue;
			$serieslist = CleanIDs($serieslist);
			if (count($serieslist) > 0)
				$cleanseriesids[$modality] = $serieslist;
		}
		$seriesids = $cleanseriesids;

		$numseries = 0;
		foreach ($seriesids as $modality => $serieslist) {
			$numseries += count($serieslist);
		}

		if ($required) {
			$checkboxstr = " checked onClick='return false' onKeyDown='return false' ";
			$checkboxreadonly = "read-only";
			$checkboxstate = "checked";
			$labelstr = "will be added";
			$numselected = $numseries;
		}
		else {
			$checkboxstr = "";
			$checkboxreadonly = "";
			$checkboxstate = "";
			$labelstr = "selected";
			$numselected = 0;
		}

		if (count((array)$seriesids) > 0) {
			?>
			<script type="text/javascript">
				/* series are added all-or-nothing: the toggle decides whether the whole list (posted
				   in the hidden seriesidstr field below) is added */
				function SelectAllSeries() {
					var checked_status = document.getElementById('includeseries').checked;
					document.getElementById('numseriesselected').innerHTML = (checked_status ? <?=(int)$numseries?> : 0);
				}
			</script>

			<div class="ui grid">
				<div class="ui four wide column">
					<div class="ui toggle <?=$checkboxreadonly?> checkbox" onChange="SelectAllSeries()">
						<input type="checkbox" name="includeseries" id="includeseries" value="1" <?=$checkboxstate?>>
						<label style="font-size:larger; font-weight: bold">Series</label>
					</div>
				</div>
				<div class="ui ten wide column">
					<div class="ui left pointing red label"><span id="numseriesselected"><?=$numselected?></span> of <?=$numseries?> series <?=$labelstr?></div> &nbsp; <? if ($msg != "") { echo $msg; } ?>
				</div>
			</div>

			<div class="ui accordion">
				<div class="title">
					<i class="dropdown icon"></i>
					View series
				</div>
				<div class="content">
					<table class="ui very compact table">
						<thead>
							<th>UID</th>
							<th>Study</th>
							<th>Series</th>
							<th>Study desc</th>
							<th>Series desc</th>
							<th>Size</th>
							<th>Num Files</th>
						</thead>
						<tbody>
						<?
							$seriesIDarray = array();
							foreach ($seriesids as $modality => $serieslist) {
								$sqlstring = "select * from $modality" . "_series a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.$modality" . "series_id in (" . InPlaceholders($serieslist) . ")";
								$result = PkgQuery($sqlstring, $serieslist, __LINE__);
								while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
									$seriesid = (int)$row[$modality . 'series_id'];
									$uid = $row['uid'];
									$studynum = $row['study_num'];
									$studydesc = $row['study_desc'];
									$seriesnum = $row['series_num'];
									$seriesdesc = $row['series_desc'];
									$seriessize = $row['series_size'];
									$seriesnumfiles = $row['numfiles'];

									$seriesIDarray[] = "$modality-$seriesid";
									?>
									<tr>
										<td><?=htmlspecialchars($uid ?? '')?></td>
										<td><?=htmlspecialchars($studynum ?? '')?></td>
										<td><?=htmlspecialchars($seriesnum ?? '')?></td>
										<td><?=htmlspecialchars($studydesc ?? '')?></td>
										<td><?=htmlspecialchars($seriesdesc ?? '')?></td>
										<td><?=HumanReadableFilesize((float)($seriessize ?? 0))?></td>
										<td><?=htmlspecialchars($seriesnumfiles ?? '')?></td>
									</tr>
									<?
								}
							}
						?>
						</tbody>
					</table>
				</div>
			</div>
			<input type="hidden" name="seriesidstr" value="<?=implode(",", $seriesIDarray);?>">
			<?
		}
		else {
			?>
			<div class="ui toggle read-only checkbox">
				<input type="checkbox" name="includeseries" value="0">
				<label style="font-size:larger; font-weight: bold">No series found</label>
			</div>
			<br>
			<?
		}
	}


	/* -------------------------------------------- */
	/* ------- DisplayFormExperiments ------------- */
	/* -------------------------------------------- */
	function DisplayFormExperiments($experimentids, $required) {
		
		$experimentids = CleanIDs($experimentids);
		$numexperiments = count($experimentids);
		
		if ($required) {
			$checkboxstr = " checked onClick='return false' onKeyDown='return false' ";
			$checkboxreadonly = "read-only";
			$checkboxstate = "checked";
			$labelstr = "will be added";
			$numselected = $numexperiments;
		}
		else {
			$checkboxstr = "";
			$checkboxreadonly = "";
			$checkboxstate = "";
			$labelstr = "selected";
			$numselected = 0;
		}

		if (count((array)$experimentids) > 0) {
			?>
			<script type="text/javascript">
				$(function() {
					$("#selectallexperiments").click(function() {
						var checked_status = this.checked;
						$(".allexperiments").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
						if (this.checked)
							document.getElementById('includeexperiments').checked = true;
					});
				});
					
				function SelectAllExperiments() {
					var checked_status = document.getElementById('includeexperiments').checked;
					$(".allexperiments").find("input[type='checkbox']").each(function() {
						this.checked = checked_status;
					});
					CheckSelectedExperimentCount();
				}

				function CheckSelectedExperimentCount(e) {
					var n = document.querySelectorAll('input[type="checkbox"].experimentcheck:checked').length;
					document.getElementById('numexperimentsselected').innerHTML = n;

					if ((e) && (e.checked)) /* e is undefined when called from SelectAll*() */
						document.getElementById('includeexperiments').checked = true;
				}
			</script>

			<div class="ui grid">
				<div class="ui four wide column">
					<div class="ui toggle <?=$checkboxreadonly?> checkbox" onChange="SelectAllExperiments()">
						<input type="checkbox" name="includeexperiments" id="includeexperiments" value="1" <?=$checkboxstate?>>
						<label style="font-size:larger; font-weight: bold">Experiments</label>
					</div>
				</div>
				<div class="ui ten wide column">
					<div class="ui left pointing red label"><span id="numexperimentsselected"><?=$numselected?></span> of <?=$numexperiments?> experiments <?=$labelstr?></div>
				</div>
			</div>

			<div class="ui accordion">
				<div class="title">
					<i class="dropdown icon"></i>
					View experiments
				</div>
				<div class="content">
					<table class="ui very compact collapsing table">
						<thead>
							<th><input type="checkbox" id="selectallexperiments" <?=($required ? "checked disabled title='All of these will be added'" : "")?>></th>
							<th>Experiment</th>
							<th>Date</th>
						</thead>
						<tbody>
						<?
							/* get subject info. there may be series from multiple subjects in this list */
							$sqlstring = "select * from experiments where experiment_id in (" . InPlaceholders($experimentids) . ")";
							$result = PkgQuery($sqlstring, $experimentids, __LINE__);
							while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
								$experimentid = $row['experiment_id'];
								$expname = $row['exp_name'];
								$expdate = $row['exp_date'];

								?>
									<tr>
										<td class="allexperiments"><input type="checkbox" name="experimentids[]" value="<?=$experimentid?>" <?=$checkboxstr?> class="experimentcheck" onClick="CheckSelectedExperimentCount(this);"></td>
										<td><a href="experiment.php?action=editform&expid=<?=(int)$experimentid?>"><?=htmlspecialchars($expname ?? '')?></a></td>
										<td><?=htmlspecialchars($expdate ?? '')?></td>
									</tr>
								<?
							}
						?>
						</tbody>
					</table>
				</div>
			</div>
			<?
		}
		else {
			?>
			<div class="ui toggle read-only checkbox">
				<input type="checkbox" name="includeexperiments" value="0">
				<label style="font-size:larger; font-weight: bold">No experiments found</label>
			</div>
			<br>
			<?
		}
	}


	/* -------------------------------------------- */
	/* ------- DisplayFormAnalyses ---------------- */
	/* -------------------------------------------- */
	function DisplayFormAnalyses($analysisids, $required) {

		$analysisids = CleanIDs($analysisids);

		/* only finished analyses can be packaged. Query them first so the counts below match
		   the rows that are listed (and posted), not every ID that was passed in */
		$analysisrows = array();
		if (count($analysisids) > 0) {
			//'complete','pending','processing','error','submitted','','notcompleted','NoMatchingStudies','rerunresults','NoMatchingStudyDependency','IncompleteDependency','BadDependency','NoMatchingSeries','OddDependencyStatus','started'
			$sqlstring = "select * from analysis where analysis_id in (" . InPlaceholders($analysisids) . ") and analysis_status in ('complete', 'error','rerunresults')";
			$result = PkgQuery($sqlstring, $analysisids, __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$analysisrows[] = $row;
			}
		}
		$numanalysis = count($analysisrows);
		$numunfinished = count($analysisids) - $numanalysis;

		if ($required) {
			$checkboxstr = " checked onClick='return false' onKeyDown='return false' ";
			$checkboxreadonly = "read-only";
			$checkboxstate = "checked";
			$labelstr = "will be added";
			$numselected = $numanalysis;
		}
		else {
			$checkboxstr = "";
			$checkboxreadonly = "";
			$checkboxstate = "";
			$labelstr = "selected";
			$numselected = 0;
		}

		if ($numanalysis > 0) {
			?>
			<script type="text/javascript">
				$(function() {
					$("#selectallanalysis").click(function() {
						var checked_status = this.checked;
						$(".allanalysis").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
						if (this.checked)
							document.getElementById('includeanalysis').checked = true;
					});
				});

				function SelectAllAnalysis() {
					var checked_status = document.getElementById('includeanalysis').checked;
					$(".allanalysis").find("input[type='checkbox']").each(function() {
						this.checked = checked_status;
					});
					CheckSelectedAnalysisCount();
				}

				function CheckSelectedAnalysisCount(e) {
					var n = document.querySelectorAll('input[type="checkbox"].analysischeck:checked').length;
					document.getElementById('numanalysisselected').innerHTML = n;

					if ((e) && (e.checked)) /* e is undefined when called from SelectAll*() */
						document.getElementById('includeanalysis').checked = true;
				}
			</script>

			<div class="ui grid">
				<div class="ui four wide column">
					<div class="ui toggle <?=$checkboxreadonly?> checkbox" onChange="SelectAllAnalysis()">
						<input type="checkbox" name="includeanalysis" id="includeanalysis" value="1" <?=$checkboxstate?>>
						<label style="font-size:larger; font-weight: bold">Analyses</label>
					</div>
				</div>
				<div class="ui ten wide column">
					<div class="ui left pointing red label"><span id="numanalysisselected"><?=$numselected?></span> of <?=$numanalysis?> analyses <?=$labelstr?></div>
					<? if ($numunfinished > 0) { ?> &nbsp; <span class="ui grey text"><?=$numunfinished?> unfinished or missing analyses not listed. Only complete, error, and rerunresults analyses can be packaged</span><? } ?>
				</div>
			</div>

			<div class="ui accordion">
				<div class="title">
					<i class="dropdown icon"></i>
					Select analyses
				</div>
				<div class="content">
					<table class="ui very compact table">
						<thead>
							<th><input type="checkbox" name="selectallanalysis" id="selectallanalysis" <?=($required ? "checked disabled title='All of these will be added'" : "")?>></th>
							<th>Analysis</th>
							<th>Date</th>
							<th>Status</th>
						</thead>
						<tbody>
						<?
							/* rows were collected above */
							foreach ($analysisrows as $row) {
								$analysisid = $row['analysis_id'];
								$analysisdate = $row['analysis_startdate'];
								$analysisstatus = $row['analysis_status'];
								?>
									<tr>
										<td class="allanalysis"><input type="checkbox" name="analysisids[]" value="<?=$analysisid?>" class="analysischeck" <?=$checkboxstr?> onClick="CheckSelectedAnalysisCount(this);"></td>
										<td><? if (UserPermissionAllowed('PIPELINE')) { ?><a href="analysis.php?action=viewfiles&analysisid=<?=(int)$analysisid?>"><?=$analysisid?></a><? } else { ?><?=(int)$analysisid?><? } ?></td>
										<td><?=htmlspecialchars($analysisdate ?? '')?></td>
										<td><?=htmlspecialchars($analysisstatus ?? '')?></td>
									</tr>
								<?
							}
						?>
						</tbody>
					</table>
				</div>
			</div>
			<?
		}
		else {
			?>
			<div class="ui toggle read-only checkbox">
				<input type="checkbox" name="includeanalysis" value="0">
				<label style="font-size:larger; font-weight: bold">No analyses found</label>
			</div>
			<? if ($numunfinished > 0) { ?> &nbsp; <span class="ui grey text"><?=$numunfinished?> selected analyses are unfinished or missing. Only complete, error, and rerunresults analyses can be packaged</span><? } ?>
			<br>
			<?
		}
	}


	/* -------------------------------------------- */
	/* ------- DisplayFormPipelines --------------- */
	/* -------------------------------------------- */
	function DisplayFormPipelines($pipelineids, $required) {

		$pipelineids = CleanIDs($pipelineids);
		$numpipelines = count($pipelineids);

		if ($required) {
			$checkboxstr = " checked onClick='return false' onKeyDown='return false' ";
			$checkboxreadonly = "read-only";
			$checkboxstate = "checked";
			$labelstr = "will be added";
			$numselected = $numpipelines;
		}
		else {
			$checkboxstr = "";
			$checkboxreadonly = "";
			$checkboxstate = "";
			$labelstr = "selected";
			$numselected = 0;
		}

		if (count((array)$pipelineids) > 0) {
			?>
			<script type="text/javascript">
				$(function() {
					$("#selectallpipelines").click(function() {
						var checked_status = this.checked;
						$(".allpipelines").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
						if (this.checked)
							document.getElementById('includepipelines').checked = true;
					});
				});
				
				function SelectAllPipelines() {
					var checked_status = document.getElementById('includepipelines').checked;
					$(".allpipelines").find("input[type='checkbox']").each(function() {
						this.checked = checked_status;
					});
					CheckSelectedPipelineCount();
				}

				function CheckSelectedPipelineCount(e) {
					var n = document.querySelectorAll('input[type="checkbox"].pipelinecheck:checked').length;
					document.getElementById('numpipelinesselected').innerHTML = n;

					if ((e) && (e.checked)) /* e is undefined when called from SelectAll*() */
						document.getElementById('includepipelines').checked = true;
				}
			</script>

			<div class="ui grid">
				<div class="ui four wide column">
					<div class="ui toggle <?=$checkboxreadonly?> checkbox" onChange="SelectAllPipelines()">
						<input type="checkbox" name="includepipelines" id="includepipelines" value="1" <?=$checkboxstate?>>
						<label style="font-size:larger; font-weight: bold">Pipelines</label>
					</div>
				</div>
				<div class="ui ten wide column">
					<div class="ui left pointing red label"><span id="numpipelinesselected"><?=$numselected?></span> of <?=$numpipelines?> pipelines <?=$labelstr?></div>
				</div>
			</div>

			<div class="ui accordion">
				<div class="title">
					<i class="dropdown icon"></i>
					View pipelines
				</div>
				<div class="content">
					<table class="ui very compact table">
						<thead>
							<th><input type="checkbox" id="selectallpipelines" <?=($required ? "checked disabled title='All of these will be added'" : "")?>></th>
							<th>Pipeline</th>
						</thead>
						<tbody>
						<?
							/* get subject info. there may be series from multiple subjects in this list */
							$sqlstring = "select * from pipelines where pipeline_id in (" . InPlaceholders($pipelineids) . ")";
							$result = PkgQuery($sqlstring, $pipelineids, __LINE__);
							while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
								$pipelineid = $row['pipeline_id'];
								$pipelinename = $row['pipeline_name'];

								?>
									<tr>
										<td class="allpipelines"><input type="checkbox" name="pipelineids[]" value="<?=$pipelineid?>" class="pipelinecheck" <?=$checkboxstr?> onClick="CheckSelectedPipelineCount(this);"></td>
										<td><? if (UserPermissionAllowed('PIPELINE')) { ?><a href="pipelines.php?action=editpipeline&id=<?=(int)$pipelineid?>"><?=htmlspecialchars($pipelinename ?? '')?></a><? } else { ?><?=htmlspecialchars($pipelinename ?? '')?><? } ?></td>
									</tr>
								<?
							}
						?>
						</tbody>
					</table>
				</div>
			</div>
			<?
		}
		else {
			?>
			<div class="ui toggle read-only checkbox">
				<input type="checkbox" name="includepipelines" value="0">
				<label style="font-size:larger; font-weight: bold">No pipelines found</label>
			</div>
			<br>
			<?
		}
	}


	/* -------------------------------------------- */
	/* ------- DisplayFormObservations ------------ */
	/* -------------------------------------------- */
	function DisplayFormObservations($enrollmentids, $required) {

		$enrollmentids = CleanIDs($enrollmentids);

		/* the true total is counted separately from the rows that are listed. A set of enrollments
		   can have 100k+ observations, and every listed row is shipped to the browser as JSON for
		   the ag-grid, so the listing is capped at OBSERVATION_DISPLAY_LIMIT. The count shown to the
		   user is always the true total, and "add all" (the master toggle) adds EVERY observation --
		   not just the listed ones -- because the server re-queries them (see AddObjectsToPackage) */
		$numobservations = 0;
		$observationRowData = array();
		if (count($enrollmentids) > 0) {
			$sqlstring = "select count(*) 'count' from observations where enrollment_id in (" . InPlaceholders($enrollmentids) . ")";
			$result = PkgQuery($sqlstring, $enrollmentids, __LINE__);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			$numobservations = (int)$row['count'];

			$sqlstring = "select a.observation_id, a.observation_name, a.observation_value, a.observation_startdate, c.uid, c.subject_id from observations a left join enrollment b on a.enrollment_id = b.enrollment_id left join subjects c on b.subject_id = c.subject_id where a.enrollment_id in (" . InPlaceholders($enrollmentids) . ") order by a.observation_id limit ?";
			$result = PkgQuery($sqlstring, array_merge($enrollmentids, array(OBSERVATION_DISPLAY_LIMIT)), __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$observationRowData[] = array(
					"id"    => (int)$row['observation_id'],
					"uid"   => (string)($row['uid'] ?? ''),
					"name"  => (string)($row['observation_name'] ?? ''),
					"value" => (string)($row['observation_value'] ?? ''),
					"date"  => (string)($row['observation_startdate'] ?? '')
				);
			}
		}
		$numobservationslisted = count($observationRowData);

		if ($numobservations <= 0) {
			?>
			<div class="ui toggle read-only checkbox">
				<input type="checkbox" name="includeobservations" value="0">
				<label style="font-size:larger; font-weight: bold">No observations found</label>
			</div>
			<br>
			<?
			return;
		}

		/* required = the whole set is always added (master toggle forced on and read-only) */
		if ($required) {
			$checkboxstate = "checked";
			$checkboxreadonly = "read-only";
			$labelstr = "will be added";
		}
		else {
			$checkboxstate = "";
			$checkboxreadonly = "";
			$labelstr = "selected";
		}

		/* json_encode rather than hand-built javascript: observation names and values are free text
		   and will contain quotes, backslashes and newlines */
		$observationData = json_encode($observationRowData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
		?>

		<!-- ag-grid v36 uses the Theming API (styles injected by the JS); no CSS import or theme class needed -->
		<script src="https://cdn.jsdelivr.net/npm/ag-grid-community@36/dist/ag-grid-community.min.js"></script>

		<div class="ui grid">
			<div class="ui six wide column">
				<div class="ui toggle <?=$checkboxreadonly?> checkbox">
					<input type="checkbox" name="includeobservations" id="includeobservations" value="1" <?=$checkboxstate?>>
					<label style="font-size:larger; font-weight: bold">Add all <?=number_format($numobservations)?> observations</label>
				</div>
			</div>
			<div class="ui ten wide column">
				<div class="ui left pointing red label"><span id="numobservationsselected"><?= $required ? $numobservations : 0 ?></span> of <?=number_format($numobservations)?> observations <?=$labelstr?></div>
			</div>
		</div>

		<? if ($numobservations > $numobservationslisted) { ?>
			<div class="ui small warning message" style="margin-top:0">
				<i class="exclamation triangle icon"></i>
				Only the first <?=number_format($numobservationslisted)?> of <?=number_format($numobservations)?> observations are listed below. To add <b>all</b> of them, use the <b>&ldquo;Add all &hellip; observations&rdquo;</b> toggle above &mdash; selecting rows in the grid adds only the rows you select.
			</div>
		<? } ?>

		<div class="ui accordion" id="observationsAccordion">
			<div class="title">
				<i class="dropdown icon"></i>
				View / select observations
			</div>
			<div class="content">
				<!-- hidden field carrying the granular (grid) selection; populated on form submit -->
				<input type="hidden" name="observationidstr" id="observationidstr" value="">
				<div id="observationsFormGrid" style="height: 45vh"></div>
			</div>
		</div>

		<script type="text/javascript">
			let gridApiFormObservations;
			const observationsRequired = <?= $required ? 'true' : 'false' ?>;
			const observationsListedCount = <?=$numobservationslisted?>;
			const observationsTotalCount = <?=$numobservations?>;

			function updateObservationSelectionUI() {
				var master = document.getElementById('includeobservations');
				var count;
				if (master && master.checked) {
					/* master toggle = add ALL observations (the server re-queries every observation
					   for these enrollments, including any beyond the listed cap) */
					count = observationsTotalCount;
				}
				else if (gridApiFormObservations) {
					count = gridApiFormObservations.getSelectedRows().length;
				}
				else {
					count = 0;
				}
				document.getElementById('numobservationsselected').innerHTML = count.toLocaleString();
			}

			/* build observationidstr just before the form submits. If the master "add all" toggle is
			   on, leave it empty: the server adds every observation via includeobservations, which is
			   NOT limited to the listed rows. Otherwise post only the selected grid rows. */
			function buildObservationIdStr() {
				var field = document.getElementById('observationidstr');
				var master = document.getElementById('includeobservations');
				if (master && master.checked) {
					field.value = "";
					return;
				}
				var ids = [];
				if (gridApiFormObservations) {
					gridApiFormObservations.getSelectedRows().forEach(function (r) { ids.push(r.id); });
				}
				field.value = ids.join(",");
			}

			const gridOptionsFormObservations = {
				columnDefs: [
					{ field: 'id', hide: true },
					{ headerName: "UID", field: "uid", editable: false },
					{ headerName: "Observation", field: "name", editable: false },
					{ headerName: "Value", field: "value", editable: false },
					{ headerName: "Date", field: "date", editable: false }
				],
				rowData: <?=$observationData?>,
				defaultColDef: { sortable: true, filter: true, resizable: true },
				rowSelection: { mode: 'multiRow', checkboxes: true, headerCheckbox: true, enableSelectionWithoutKeys: true },
				animateRows: false,
				suppressMovableColumns: true,
				onSelectionChanged: function() {
					/* picking rows in the grid means "a subset", so clear the master "add all"
					   toggle to avoid ambiguity (skip in required mode, where all are always added) */
					var master = document.getElementById('includeobservations');
					if (master && master.checked && !observationsRequired) {
						$('#includeobservations').closest('.ui.checkbox').checkbox('set unchecked');
					}
					updateObservationSelectionUI();
				}
			};

			$(document).ready(function() {
				const eGridDiv = document.getElementById("observationsFormGrid");
				gridApiFormObservations = agGrid.createGrid(eGridDiv, gridOptionsFormObservations);

				/* master toggle keeps the count label in sync */
				$('#includeobservations').on('change', function() {
					updateObservationSelectionUI();
				});

				/* the grid starts inside a collapsed accordion (display:none); resize it once the
				   panel is revealed so columns lay out against the real width */
				$('#observationsAccordion .title').on('click', function() {
					setTimeout(function() {
						if (gridApiFormObservations) gridApiFormObservations.sizeColumnsToFit();
					}, 50);
				});

				/* populate the hidden id string right before the containing form submits */
				var form = document.getElementById('observationidstr').form;
				if (form) form.addEventListener('submit', buildObservationIdStr);

				updateObservationSelectionUI();
			});
		</script>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayFormInterventions ----------- */
	/* -------------------------------------------- */
	function DisplayFormInterventions($enrollmentids, $required) {

		$enrollmentids = CleanIDs($enrollmentids);

		$interventionrows = array();
		$numinterventions = 0;
		if (count($enrollmentids) > 0) {
			$sqlstring = "select * from interventions a left join enrollment b on a.enrollment_id = b.enrollment_id left join subjects c on b.subject_id = c.subject_id where a.enrollment_id in (" . InPlaceholders($enrollmentids) . ")";
			$result = PkgQuery($sqlstring, $enrollmentids, __LINE__);
			$numinterventions = mysqli_num_rows($result);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$interventionrows[] = $row;
			}
		}

		if ($required) {
			$checkboxstr = " checked onClick='return false' onKeyDown='return false' ";
			$checkboxreadonly = "read-only";
			$checkboxstate = "checked";
			$labelstr = "will be added";
			$numselected = $numinterventions;
		}
		else {
			$checkboxstr = "";
			$checkboxreadonly = "";
			$checkboxstate = "";
			$labelstr = "selected";
			$numselected = 0;
		}

		if ((count((array)$enrollmentids) > 0) && ($numinterventions > 0)) {
			?>
			<script type="text/javascript">
				$(function() {
					$("#selectallinterventions").click(function() {
						var checked_status = this.checked;
						$(".allinterventions").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
						if (this.checked)
							document.getElementById('includeinterventions').checked = true;
					});
				});

				function SelectAllInterventions() {
					var checked_status = document.getElementById('includeinterventions').checked;
					$(".allinterventions").find("input[type='checkbox']").each(function() {
						this.checked = checked_status;
					});
					CheckSelectedInterventionCount();
				}

				function CheckSelectedInterventionCount(e) {
					var n = document.querySelectorAll('input[type="checkbox"].interventioncheck:checked').length;
					document.getElementById('numinterventionsselected').innerHTML = n;

					if ((e) && (e.checked)) /* e is undefined when called from SelectAll*() */
						document.getElementById('includeinterventions').checked = true;
				}
			</script>

			<div class="ui grid">
				<div class="ui four wide column">
					<div class="ui toggle <?=$checkboxreadonly?> checkbox" onChange="SelectAllInterventions()">
						<input type="checkbox" name="includeinterventions" id="includeinterventions" value="1" <?=$checkboxstate?>>
						<label style="font-size:larger; font-weight: bold">Interventions</label>
					</div>
				</div>
				<div class="ui ten wide column">
					<div class="ui left pointing red label"><span id="numinterventionsselected"><?=$numselected?></span> of <?=$numinterventions?> interventions <?=$labelstr?></div>
				</div>
			</div>

			<div class="ui accordion">
				<div class="title">
					<i class="dropdown icon"></i>
					View interventions
				</div>
				<div class="content">
					<table class="ui very compact table">
						<thead>
							<th><input type="checkbox" id="selectallinterventions" <?=($required ? "checked disabled title='All of these will be added'" : "")?>></th>
							<th>UID</th>
							<th>Intervention</th>
							<th>Dose desc</th>
							<th>Date</th>
						</thead>
						<tbody>
						<?
							/* rows were collected above. there may be interventions from multiple subjects in this list */
							foreach ($interventionrows as $row) {
								$uid = $row['uid'];
								$subjectid = $row['subject_id'];
								$interventiondate = $row['startdate'];
								$interventionid = $row['intervention_id'];
								$dosedesc = $row['dosedesc'];
								$interventionname = $row['intervention_name'];
								?>
									<tr>
										<td class="allinterventions"><input type="checkbox" name="interventionids[]" value="<?=$interventionid?>" <?=$checkboxstr?> class="interventioncheck" onClick="CheckSelectedInterventionCount(this);"></td>
										<td><a href="subjects.php?subjectid=<?=$subjectid?>"><?=htmlspecialchars($uid ?? '')?></a></td>
										<td><?=htmlspecialchars($interventionname ?? '')?></td>
										<td><?=htmlspecialchars($dosedesc ?? '')?></td>
										<td><?=htmlspecialchars($interventiondate ?? '')?></td>
									</tr>
								<?
							}
						?>
						</tbody>
					</table>
				</div>
			</div>
			<?
		}
		else {
			?>
			<div class="ui toggle read-only checkbox">
				<input type="checkbox" name="includeinterventions" value="0">
				<label style="font-size:larger; font-weight: bold">No interventions found</label>
			</div>
			<br>
			<?
		}
	}


	/* -------------------------------------------- */
	/* ------- RemoveObject ----------------------- */
	/* -------------------------------------------- */
	function RemoveObject($packageid, $objecttype, $objectids) {

		$packageid = (int)$packageid;

		/* these are row ids from a package_* table, supplied by the browser. Cast to int and
		   discard anything that is not a positive integer */
		$ids = array();
		foreach ((array)$objectids as $objectid) {
			$objectid = (int)trim($objectid);
			if ($objectid > 0)
				$ids[] = $objectid;
		}

		/* removing a subject also removes all of its data from the package, so it has its own handler */
		if ($objecttype == "enrollment") {
			RemovePackageEnrollments($packageid, $ids);
			return;
		}

		/* objecttype -> table, row id column, label. Any type not in this list is rejected, so the
		   table and column names used below are never derived from user input */
		$objecttables = array(
			"series"       => array("package_series",        "packageseries_id",       "series"),
			"observation"  => array("package_observations",  "packageobservation_id",  "observations"),
			"intervention" => array("package_interventions", "packageintervention_id", "interventions"),
			"experiment"   => array("package_experiments",   "packageexperiment_id",   "experiments"),
			"pipeline"     => array("package_pipelines",     "packagepipeline_id",     "pipelines"),
			"analysis"     => array("package_analyses",      "packageanalysis_id",     "analyses")
		);

		if (!isset($objecttables[$objecttype])) {
			Error("Cannot remove objects of type [" . htmlspecialchars($objecttype ?? '') . "] from a package");
			return;
		}

		if (count($ids) < 1) {
			Notice("No objects were selected, nothing was removed");
			return;
		}

		list($objecttable, $idcolumn, $label) = $objecttables[$objecttype];

		/* bound parameters, and scoped to this package, so a row id belonging to a different
		   package can never be deleted */
		$placeholders = implode(",", array_fill(0, count($ids), '?'));
		$sqlstring = "delete from $objecttable where package_id = ? and $idcolumn in ($placeholders)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		$types = 'i' . str_repeat('i', count($ids));
		$params = array_merge(array($packageid), $ids);
		mysqli_stmt_bind_param($stmt, $types, ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		$numremoved = mysqli_stmt_affected_rows($stmt);
		mysqli_stmt_close($stmt);

		Notice("Removed $numremoved $label");
	}


	/* -------------------------------------------- */
	/* ------- GetPackageSeriesModalities --------- */
	/* -------------------------------------------- */
	/* returns array(valid, invalid): the distinct modalities of this package's series, split into
	   those with a <modality>_series table (safe to interpolate as a table name) and those without */
	function GetPackageSeriesModalities($packageid) {
		$valid = array();
		$invalid = array();
		$result = PkgQuery("select distinct modality from package_series where package_id = ?", array((int)$packageid), __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$modality = strtolower(trim($row['modality'] ?? ''));
			if (IsSeriesModality($modality))
				$valid[$modality] = $modality;
			else
				$invalid[] = (string)$row['modality'];
		}
		return array(array_values($valid), $invalid);
	}


	/* -------------------------------------------- */
	/* ------- RemovePackageEnrollments ----------- */
	/* -------------------------------------------- */
	/* remove subjects (package_enrollments rows) from a package, along with everything of theirs in
	   the package: series, observations, interventions, and analyses. Experiments and pipelines are
	   not tied to a subject, so they stay. Only package rows are deleted, never NiDB data */
	function RemovePackageEnrollments($packageid, $packageenrollmentids) {
		$packageid = (int)$packageid;
		$packageenrollmentids = CleanIDs($packageenrollmentids);
		if (count($packageenrollmentids) < 1) {
			Notice("No subjects were selected, nothing was removed");
			return;
		}

		/* map the package row IDs to enrollment IDs, scoped to this package */
		$enrollmentids = array();
		$sqlstring = "select enrollment_id from package_enrollments where package_id = ? and packageenrollment_id in (" . InPlaceholders($packageenrollmentids) . ")";
		$result = PkgQuery($sqlstring, array_merge(array($packageid), $packageenrollmentids), __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$enrollmentids[] = (int)$row['enrollment_id'];
		}
		$enrollmentids = CleanIDs($enrollmentids);
		if (count($enrollmentids) < 1) {
			Notice("The selected subjects are not in this package, nothing was removed");
			return;
		}
		$in = InPlaceholders($enrollmentids);

		/* series: each modality has its own table, joined to the study to find the enrollment */
		$numseries = 0;
		list($modalities, $invalidmodalities) = GetPackageSeriesModalities($packageid);
		foreach ($modalities as $modality) {
			$sqlstring = "delete ps from package_series ps inner join $modality" . "_series x on ps.series_id = x.$modality" . "series_id inner join studies st on x.study_id = st.study_id where ps.package_id = ? and ps.modality = ? and st.enrollment_id in ($in)";
			PkgQuery($sqlstring, array_merge(array($packageid, $modality), $enrollmentids), __LINE__, $affected);
			$numseries += $affected;
		}

		$sqlstring = "delete po from package_observations po inner join observations o on po.observation_id = o.observation_id where po.package_id = ? and o.enrollment_id in ($in)";
		PkgQuery($sqlstring, array_merge(array($packageid), $enrollmentids), __LINE__, $numobservations);

		$sqlstring = "delete pi from package_interventions pi inner join interventions i on pi.intervention_id = i.intervention_id where pi.package_id = ? and i.enrollment_id in ($in)";
		PkgQuery($sqlstring, array_merge(array($packageid), $enrollmentids), __LINE__, $numinterventions);

		$sqlstring = "delete pa from package_analyses pa inner join analysis a on pa.analysis_id = a.analysis_id inner join studies st on a.study_id = st.study_id where pa.package_id = ? and st.enrollment_id in ($in)";
		PkgQuery($sqlstring, array_merge(array($packageid), $enrollmentids), __LINE__, $numanalyses);

		$sqlstring = "delete from package_enrollments where package_id = ? and enrollment_id in ($in)";
		PkgQuery($sqlstring, array_merge(array($packageid), $enrollmentids), __LINE__, $numsubjects);

		Notice("Removed $numsubjects subjects from the package, along with their $numseries series, $numobservations observations, $numinterventions interventions, and $numanalyses analyses", "Subjects removed");
	}


	/* -------------------------------------------- */
	/* ------- GetPackageSubjects ----------------- */
	/* -------------------------------------------- */
	/* the subjects (package_enrollments rows) in this package, with how many of each object type
	   the package holds for each one, so the user can see what removing a subject also removes */
	/* $includeobservations = false skips the per-subject observation count, which is slow on large
	   packages, and leaves 'observations' as null. DisplayPackage() loads it afterwards through
	   GetPackageSubjectObservationCounts() */
	function GetPackageSubjects($packageid, $includeobservations = true) {
		$packageid = (int)$packageid;
		$subjects = array();
		$byenrollment = array();

		$sqlstring = "select pe.packageenrollment_id, pe.enrollment_id, pe.package_subjectid, s.uid, s.subject_id, p.project_name from package_enrollments pe left join enrollment e on pe.enrollment_id = e.enrollment_id left join subjects s on e.subject_id = s.subject_id left join projects p on e.project_id = p.project_id where pe.package_id = ? order by s.uid";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$enrollmentid = (int)$row['enrollment_id'];
			$subjects[$enrollmentid] = array(
				"objectid" => (int)$row['packageenrollment_id'],
				"uid" => (string)($row['uid'] ?? ''),
				"subjectid" => (int)($row['subject_id'] ?? 0),
				"altuid" => (string)($row['package_subjectid'] ?? ''),
				"projectname" => (string)($row['project_name'] ?? ''),
				"series" => 0, "observations" => ($includeobservations ? 0 : null), "interventions" => 0, "analyses" => 0
			);
		}
		if (count($subjects) < 1)
			return $subjects;

		/* per-enrollment counts. Each query returns (enrollment_id, count) */
		$countqueries = array();
		list($modalities, $invalidmodalities) = GetPackageSeriesModalities($packageid);
		foreach ($modalities as $modality) {
			$countqueries[] = array("series", "select st.enrollment_id, count(*) 'count' from package_series ps inner join $modality" . "_series x on ps.series_id = x.$modality" . "series_id inner join studies st on x.study_id = st.study_id where ps.package_id = ? and ps.modality = ? group by st.enrollment_id", array($packageid, $modality));
		}
		$countqueries[] = array("interventions", "select i.enrollment_id, count(*) 'count' from package_interventions pi inner join interventions i on pi.intervention_id = i.intervention_id where pi.package_id = ? group by i.enrollment_id", array($packageid));
		$countqueries[] = array("analyses", "select st.enrollment_id, count(*) 'count' from package_analyses pa inner join analysis a on pa.analysis_id = a.analysis_id inner join studies st on a.study_id = st.study_id where pa.package_id = ? group by st.enrollment_id", array($packageid));

		foreach ($countqueries as list($label, $sqlstring, $params)) {
			$result = PkgQuery($sqlstring, $params, __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$enrollmentid = (int)$row['enrollment_id'];
				if (isset($subjects[$enrollmentid]))
					$subjects[$enrollmentid][$label] += (int)$row['count'];
			}
		}

		if ($includeobservations) {
			foreach (GetPackageSubjectObservationCounts($packageid) as $enrollmentid => $count) {
				if (isset($subjects[$enrollmentid]))
					$subjects[$enrollmentid]['observations'] = $count;
			}
		}

		return $subjects;
	}


	/* -------------------------------------------- */
	/* ------- GetPackageSubjectObservationCounts - */
	/* -------------------------------------------- */
	/* number of package observations per enrollment, as enrollment_id => count. Enrollments with
	   no observations are not returned */
	function GetPackageSubjectObservationCounts($packageid) {
		$counts = array();
		$sqlstring = "select o.enrollment_id, count(*) 'count' from package_observations po inner join observations o on po.observation_id = o.observation_id where po.package_id = ? group by o.enrollment_id";
		$result = PkgQuery($sqlstring, array((int)$packageid), __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))
			$counts[(int)$row['enrollment_id']] = (int)$row['count'];

		return $counts;
	}


	/* -------------------------------------------- */
	/* ------- PrunePackageMissingObjects --------- */
	/* -------------------------------------------- */
	/* A package is only a list of pointers to NiDB data until it is exported, and the rest of NiDB
	   does not check packages before deleting or changing data. So when a package is opened (or
	   exported), drop any pointer whose object no longer exists, and tell the user what was
	   removed. An object is gone if its row was deleted, or if the subject it belongs to was
	   deleted (subjects are soft-deleted with isactive = 0). Returns label => number removed */
	function PrunePackageMissingObjects($packageid) {
		$packageid = (int)$packageid;
		$removed = array();

		/* subject is gone: no enrollment, no subject, or an inactive subject */
		$subjectgone = "(s.subject_id is null or s.isactive = 0)";

		$sqlstring = "delete pe from package_enrollments pe left join enrollment e on pe.enrollment_id = e.enrollment_id left join subjects s on e.subject_id = s.subject_id where pe.package_id = ? and $subjectgone";
		PkgQuery($sqlstring, array($packageid), __LINE__, $removed['subjects']);

		/* series with a modality that has no series table can never be resolved */
		$removed['series'] = 0;
		list($modalities, $invalidmodalities) = GetPackageSeriesModalities($packageid);
		foreach ($invalidmodalities as $modality) {
			PkgQuery("delete from package_series where package_id = ? and modality = ?", array($packageid, (string)$modality), __LINE__, $affected);
			$removed['series'] += $affected;
		}
		foreach ($modalities as $modality) {
			$sqlstring = "delete ps from package_series ps left join $modality" . "_series x on ps.series_id = x.$modality" . "series_id left join studies st on x.study_id = st.study_id left join enrollment e on st.enrollment_id = e.enrollment_id left join subjects s on e.subject_id = s.subject_id where ps.package_id = ? and ps.modality = ? and $subjectgone";
			PkgQuery($sqlstring, array($packageid, $modality), __LINE__, $affected);
			$removed['series'] += $affected;
		}

		$sqlstring = "delete po from package_observations po left join observations o on po.observation_id = o.observation_id left join enrollment e on o.enrollment_id = e.enrollment_id left join subjects s on e.subject_id = s.subject_id where po.package_id = ? and $subjectgone";
		PkgQuery($sqlstring, array($packageid), __LINE__, $removed['observations']);

		$sqlstring = "delete pi from package_interventions pi left join interventions i on pi.intervention_id = i.intervention_id left join enrollment e on i.enrollment_id = e.enrollment_id left join subjects s on e.subject_id = s.subject_id where pi.package_id = ? and $subjectgone";
		PkgQuery($sqlstring, array($packageid), __LINE__, $removed['interventions']);

		$sqlstring = "delete pa from package_analyses pa left join analysis a on pa.analysis_id = a.analysis_id left join studies st on a.study_id = st.study_id left join enrollment e on st.enrollment_id = e.enrollment_id left join subjects s on e.subject_id = s.subject_id where pa.package_id = ? and $subjectgone";
		PkgQuery($sqlstring, array($packageid), __LINE__, $removed['analyses']);

		$sqlstring = "delete px from package_experiments px left join experiments x on px.experiment_id = x.experiment_id where px.package_id = ? and x.experiment_id is null";
		PkgQuery($sqlstring, array($packageid), __LINE__, $removed['experiments']);

		$sqlstring = "delete pp from package_pipelines pp left join pipelines p on pp.pipeline_id = p.pipeline_id where pp.package_id = ? and p.pipeline_id is null";
		PkgQuery($sqlstring, array($packageid), __LINE__, $removed['pipelines']);

		return array_filter($removed, function($n) { return ((int)$n > 0); });
	}


	/* -------------------------------------------- */
	/* ------- PrunePackage ----------------------- */
	/* -------------------------------------------- */
	/* user-requested prune from the Operations section. Reports what was removed, or that
	   nothing was missing */
	function PrunePackage($packageid) {
		$removed = PrunePackageMissingObjects($packageid);
		if (count($removed) < 1)
			Notice("No missing objects found. Every object in this package still exists in NiDB.");
		else
			ShowPrunedObjects($removed);
	}


	/* -------------------------------------------- */
	/* ------- ShowPrunedObjects ------------------ */
	/* -------------------------------------------- */
	/* tell the user what PrunePackageMissingObjects() removed. Prints nothing if nothing was removed */
	function ShowPrunedObjects($removed) {
		if (count($removed) < 1)
			return;

		$parts = array();
		foreach ($removed as $label => $num)
			$parts[] = (int)$num . " $label";

		Warning("This package contained " . implode(", ", $parts) . " that no longer exist in NiDB (the object was deleted, or the subject it belongs to was deleted). They have been removed from the package.");
	}


	/* -------------------------------------------- */
	/* ------- AddObjectsToPackage ---------------- */
	/* -------------------------------------------- */
	function AddObjectsToPackage($packageid, $enrollmentids, $seriesids, $experimentids, $analysisids, $pipelineids, $interventionids, $observationids, $includeseries, $includeinterventions, $includeobservations, $includeexperiments, $includeanalysis, $includepipelines, $studyids = array()) {

		/* perform data checks. Every object is identified by an integer ID except series, which
		   are "<modality>-<id>" and are validated below */
		$packageid = (int)$packageid;
		$enrollmentids = CleanIDs($enrollmentids);
		$experimentids = CleanIDs($experimentids);
		$analysisids = CleanIDs($analysisids);
		$pipelineids = CleanIDs($pipelineids);
		$interventionids = CleanIDs($interventionids);
		$observationids = CleanIDs($observationids);

		/* raw data can only be packaged from projects where the user has View Data. The add form
		   only lists permitted objects, but the request can carry any IDs, so check them again here.
		   "Add all observations" below re-queries by enrollment, so it is covered by the
		   enrollment check */
		$skipped = array();
		$enrollmentids = FilterViewableData("enrollment", $enrollmentids, "", $numskipped);
		if ($numskipped > 0) $skipped[] = "$numskipped enrollments";
		$interventionids = FilterViewableData("intervention", $interventionids, "", $numskipped);
		if ($numskipped > 0) $skipped[] = "$numskipped interventions";
		$observationids = FilterViewableData("observation", $observationids, "", $numskipped);
		if ($numskipped > 0) $skipped[] = "$numskipped observations";

		/* series are "<modality>-<id>". Group them by modality so each group can be checked */
		$seriesbymodality = array();
		$numseriesskipped = 0;
		if (($includeseries) && (is_array($seriesids))) {
			foreach ($seriesids as $seriesid) {
				/* each entry must be "<modality>-<id>", for a modality that has a series table.
				   Re-validate here because this list can also arrive directly as seriesids[]
				   without passing the check at the top of the page */
				if (!preg_match('/^([a-z]+)-([0-9]+)$/', strtolower(trim((string)$seriesid)), $parts)) {
					$numseriesskipped++;
					continue;
				}
				$seriesbymodality[$parts[1]][] = (int)$parts[2];
			}
			foreach ($seriesbymodality as $mod => $sids) {
				$seriesbymodality[$mod] = FilterViewableData("series", $sids, $mod, $numskipped);
				$numseriesskipped += $numskipped;
			}
		}
		if ($numseriesskipped > 0) $skipped[] = "$numseriesskipped series";

		$numobjects = 0;
		$msg = "";

		/* add any enrollments. Every count below is the number of rows actually inserted. Objects
		   already in the package are skipped by "insert ignore" and reported separately */
		if (count($enrollmentids) > 0) {
			$numadded = InsertPackageEnrollments($packageid, $enrollmentids);
			$numobjects += $numadded;
			$msg .= AddedObjectsMsg($numadded, count($enrollmentids), "enrollments");
		}

		/* add any series, if the Series toggle was on. On the study and series add forms the toggle
		   is forced on; on the enrollment form series are optional */
		$numseriessubmitted = 0;
		$numseriesadded = 0;
		foreach ($seriesbymodality as $mod => $sids) {
			foreach ($sids as $sid) {
				$sqlstring = "insert ignore into package_series (package_id, modality, series_id) values (?, ?, ?)";
				PkgQuery($sqlstring, array($packageid, (string)$mod, (int)$sid), __LINE__, $affected);
				$numseriesadded += $affected;
				$numseriessubmitted++;
			}
		}
		if ($numseriessubmitted > 0) {
			$numobjects += $numseriesadded;
			$msg .= AddedObjectsMsg($numseriesadded, $numseriessubmitted, "series");
		}

		/* add any experiments, analyses, pipelines, and interventions. Each is only added if its
		   section's "include" toggle was on. The table and column names come from this list, never
		   from user input */
		$objecttypes = array(
			array($experimentids,   $includeexperiments,   "package_experiments",   "experiment_id",   "experiments"),
			array($analysisids,     $includeanalysis,      "package_analyses",      "analysis_id",     "analyses"),
			array($pipelineids,     $includepipelines,     "package_pipelines",     "pipeline_id",     "pipelines"),
			array($interventionids, $includeinterventions, "package_interventions", "intervention_id", "interventions")
		);
		foreach ($objecttypes as list($ids, $include, $objecttable, $idcolumn, $label)) {
			if ((count($ids) > 0) && ($include)) {
				$numadded = 0;
				foreach ($ids as $id) {
					$sqlstring = "insert ignore into $objecttable (package_id, $idcolumn) values (?, ?)";
					PkgQuery($sqlstring, array($packageid, $id), __LINE__, $affected);
					$numadded += $affected;
				}
				$numobjects += $numadded;
				$msg .= AddedObjectsMsg($numadded, count($ids), $label);
			}
		}

		/* Observations. Two mutually exclusive paths:
		     1. "Add all" (includeobservations) -- re-query and add EVERY observation for these
		        enrollments. This is unbounded and deliberately ignores the incoming id list, so
		        it adds all observations even when the add form only listed the first N.
		     2. otherwise, add just the granular subset the user selected in the grid (arrives as
		        observationidstr -> $observationids). */
		$addedallobservations = false;
		if (($includeobservations) && (count($enrollmentids) > 0)) {
			$observationids = array();
			$sqlstring = "select observation_id from observations where enrollment_id in (" . InPlaceholders($enrollmentids) . ")";
			$result = PkgQuery($sqlstring, $enrollmentids, __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$observationids[] = (int)$row['observation_id'];
			}
			$addedallobservations = true;
		}
		if (count($observationids) > 0) {
			$numobsadded = InsertPackageObservations($packageid, $observationids);
			$numobjects += $numobsadded;
			$msg .= AddedObjectsMsg($numobsadded, count($observationids), "observations");
		}

		/* series, analyses, interventions, and observations each belong to a subject. A package
		   lists its subjects through package_enrollments, and removing a subject removes its data
		   through that row, so make sure the subject of every object added above is in the
		   package. The form normally posts these enrollments, but the request can't be trusted to.
		   The enrollments are raw data, so only ones the user can view are added */
		$ownerenrollmentids = array();
		foreach ($seriesbymodality as $mod => $sids) {
			$ownerenrollmentids = array_merge($ownerenrollmentids, GetObjectEnrollments("select distinct st.enrollment_id from $mod" . "_series x inner join studies st on x.study_id = st.study_id where x.$mod" . "series_id in (", $sids));
		}
		if ($includeanalysis)
			$ownerenrollmentids = array_merge($ownerenrollmentids, GetObjectEnrollments("select distinct st.enrollment_id from analysis a inner join studies st on a.study_id = st.study_id where a.analysis_id in (", $analysisids));
		if ($includeinterventions)
			$ownerenrollmentids = array_merge($ownerenrollmentids, GetObjectEnrollments("select distinct enrollment_id from interventions where intervention_id in (", $interventionids));
		/* "add all" observations were found through $enrollmentids, so their subjects are already in */
		if (!$addedallobservations)
			$ownerenrollmentids = array_merge($ownerenrollmentids, GetObjectEnrollments("select distinct enrollment_id from observations where observation_id in (", $observationids));

		/* enrollments posted with the form were already added above */
		$ownerenrollmentids = array_diff(CleanIDs($ownerenrollmentids), $enrollmentids);
		$ownerenrollmentids = FilterViewableData("enrollment", $ownerenrollmentids, "", $numskipped);
		if (count($ownerenrollmentids) > 0) {
			$numsubjectsadded = InsertPackageEnrollments($packageid, $ownerenrollmentids);
			if ($numsubjectsadded > 0)
				$msg .= "Added $numsubjectsadded subjects that the added data belongs to<br>";
		}

		if (count($skipped) > 0)
			$msg .= "<br>Not added (they don't exist, or you don't have View Data permission on their project): " . implode(", ", $skipped) . "<br>";

		/* a package holds a study only through its series, so name any submitted study that got
		   no series added. Only studies the user can view are named */
		$studyids = FilterViewableData("study", $studyids, "", $numskipped);
		if (count($studyids) > 0) {
			$studieswithseries = array();
			foreach ($seriesbymodality as $mod => $sids) {
				$sids = CleanIDs($sids);
				if (count($sids) < 1)
					continue;
				$sqlstring = "select distinct study_id from $mod" . "_series where $mod" . "series_id in (" . InPlaceholders($sids) . ")";
				$result = PkgQuery($sqlstring, $sids, __LINE__);
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					$studieswithseries[(int)$row['study_id']] = true;
				}
			}

			$emptystudyids = array();
			foreach ($studyids as $studyid) {
				if (!isset($studieswithseries[$studyid]))
					$emptystudyids[] = $studyid;
			}

			if (count($emptystudyids) > 0) {
				$names = array();
				$sqlstring = "select a.study_num, c.uid from studies a left join enrollment b on a.enrollment_id = b.enrollment_id left join subjects c on b.subject_id = c.subject_id where a.study_id in (" . InPlaceholders($emptystudyids) . ") order by c.uid, a.study_num";
				$result = PkgQuery($sqlstring, $emptystudyids, __LINE__);
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					$names[] = htmlspecialchars(($row['uid'] ?? '') . ($row['study_num'] ?? ''));
				}
				$msg .= "<br>" . count($emptystudyids) . " studies have no series and were not added: " . implode(", ", $names) . "<br>";
			}
		}

		$title = "Added $numobjects objects to package";
		Notice($msg, $title);
	}


	/* -------------------------------------------- */
	/* ------- InsertPackageObservations ---------- */
	/* -------------------------------------------- */
	/* add observations to a package, 100 rows per insert. Returns the number of rows inserted,
	   which excludes observations already in the package */
	function InsertPackageObservations($packageid, $observationids) {
		$packageid = (int)$packageid;
		$observationids = CleanIDs($observationids);

		$numinserted = 0;
		foreach (array_chunk($observationids, 100) as $chunk) {
			$rows = array();
			$params = array();
			foreach ($chunk as $observationid) {
				$rows[] = "(?, ?)";
				$params[] = $packageid;
				$params[] = $observationid;
			}
			$sqlstring = "insert ignore into package_observations (package_id, observation_id) values " . implode(",", $rows);
			PkgQuery($sqlstring, $params, __LINE__, $affected);
			$numinserted += $affected;
		}

		return $numinserted;
	}


	/* -------------------------------------------- */
	/* ------- InsertPackageEnrollments ----------- */
	/* -------------------------------------------- */
	/* add enrollments to a package, with each enrollment's primary alternate UID. Returns the
	   number of rows inserted, which excludes enrollments already in the package */
	function InsertPackageEnrollments($packageid, $enrollmentids) {
		$packageid = (int)$packageid;

		$numinserted = 0;
		foreach (CleanIDs($enrollmentids) as $enrollmentid) {
			list($uid, $subjectid, $altuid, $projectname, $projectid) = GetEnrollmentInfo($enrollmentid);
			$sqlstring = "insert ignore into package_enrollments (package_id, enrollment_id, package_subjectid) values (?, ?, ?)";
			PkgQuery($sqlstring, array($packageid, $enrollmentid, (string)$altuid), __LINE__, $affected);
			$numinserted += $affected;
		}

		return $numinserted;
	}


	/* -------------------------------------------- */
	/* ------- GetObjectEnrollments --------------- */
	/* -------------------------------------------- */
	/* the enrollment IDs that own these objects. $sqlprefix is a select returning enrollment_id,
	   ending in "in (". The IDs are bound in chunks of 1000 to keep each statement small */
	function GetObjectEnrollments($sqlprefix, $ids) {
		$enrollmentids = array();
		foreach (array_chunk(CleanIDs($ids), 1000) as $chunk) {
			$result = PkgQuery($sqlprefix . InPlaceholders($chunk) . ")", $chunk, __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$enrollmentid = (int)$row['enrollment_id'];
				if ($enrollmentid > 0)
					$enrollmentids[$enrollmentid] = $enrollmentid;
			}
		}
		return array_values($enrollmentids);
	}


	/* -------------------------------------------- */
	/* ------- AddedObjectsMsg -------------------- */
	/* -------------------------------------------- */
	/* "Added 3 series (2 were already in the package)<br>" */
	function AddedObjectsMsg($numadded, $numsubmitted, $label) {
		$msg = "Added " . (int)$numadded . " $label";
		$numexisting = (int)$numsubmitted - (int)$numadded;
		if ($numexisting > 0)
			$msg .= " ($numexisting were already in the package)";
		return "$msg<br>";
	}


	/* -------------------------------------------- */
	/* ------- UpdatePackage ---------------------- */
	/* -------------------------------------------- */
	function UpdatePackage($packageid,$packagename,$packagedesc,$packageformat,$subjectdirformat,$studydirformat,$seriesdirformat,$readme,$notes,$license,$changes) {

		$packageid = (int)$packageid;
		$packagename = trim((string)$packagename);
		list($packageformat, $subjectdirformat, $studydirformat, $seriesdirformat) = CleanPackageFormats($packageformat, $subjectdirformat, $studydirformat, $seriesdirformat);

		if ($packagename == "") {
			Error("Package name cannot be blank. The package was not updated.");
			return false;
		}

		/* package names are unique per owner (unique key user_id + package_name). The owner may
		   not be the current user if an admin is editing, so check against the package's owner */
		$result = PkgQuery("select user_id from packages where package_id = ?", array($packageid), __LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$ownerid = (int)($row['user_id'] ?? 0);
		if (PackageNameExists($ownerid, $packagename, $packageid)) {
			Error("A package named <b>" . htmlspecialchars($packagename) . "</b> already exists. The package was not updated.");
			return false;
		}

		/* update the package */
		$sqlstring = "update packages set package_name = ?, package_desc = ?, package_subjectdirformat = ?, package_studydirformat = ?, package_seriesdirformat = ?, package_dataformat = ?, package_license = ?, package_readme = ?, package_changes = ?, package_notes = ? where package_id = ?";
		$params = array((string)$packagename, (string)$packagedesc, (string)$subjectdirformat, (string)$studydirformat, (string)$seriesdirformat, (string)$packageformat, (string)$license, (string)$readme, (string)$changes, (string)$notes, (int)$packageid);
		/* the duplicate-name case is caught above. Any other failure is reported by
		   MySQLiBoundQuery() itself */
		PkgQuery($sqlstring, $params, __LINE__);

		Notice(htmlspecialchars($packagename) . " updated");
		return true;
	}


	/* -------------------------------------------- */
	/* ------- PackageNameExists ------------------ */
	/* -------------------------------------------- */
	/* true if this user already has a package with this name, other than $excludepackageid */
	function PackageNameExists($userid, $packagename, $excludepackageid = 0) {
		$sqlstring = "select package_id from packages where user_id = ? and package_name = ? and package_id <> ?";
		$result = PkgQuery($sqlstring, array((int)$userid, (string)$packagename, (int)$excludepackageid), __LINE__);
		return (($result) && (mysqli_num_rows($result) > 0));
	}


	/* -------------------------------------------- */
	/* ------- CleanPackageFormats ---------------- */
	/* -------------------------------------------- */
	/* the format columns are NOT NULL enums. Anything not in the enum (including a blank value from
	   a dropdown that was never chosen) becomes the column default, 'orig' */
	function CleanPackageFormats($packageformat, $subjectdirformat, $studydirformat, $seriesdirformat) {
		$dataformats = array('orig', 'anon', 'anonfull', 'nifti3d', 'nifti3dgz', 'nifti4d', 'nifti4dgz');
		$dirformats = array('orig', 'seq');

		$packageformat = in_array($packageformat, $dataformats, true) ? $packageformat : 'orig';
		$subjectdirformat = in_array($subjectdirformat, $dirformats, true) ? $subjectdirformat : 'orig';
		$studydirformat = in_array($studydirformat, $dirformats, true) ? $studydirformat : 'orig';
		$seriesdirformat = in_array($seriesdirformat, $dirformats, true) ? $seriesdirformat : 'orig';

		return array($packageformat, $subjectdirformat, $studydirformat, $seriesdirformat);
	}


	/* -------------------------------------------- */
	/* ------- AddPackage ------------------------- */
	/* -------------------------------------------- */
	function AddPackage($packagename,$packagedesc,$packageformat,$subjectdirformat,$studydirformat,$seriesdirformat,$readme,$notes,$license,$changes) {

		$packagename = trim((string)$packagename);
		list($packageformat, $subjectdirformat, $studydirformat, $seriesdirformat) = CleanPackageFormats($packageformat, $subjectdirformat, $studydirformat, $seriesdirformat);

		if ($packagename == "") {
			Error("Package name cannot be blank. The package was not created.");
			return false;
		}

		/* package names are unique per user (unique key user_id + package_name) */
		if (PackageNameExists((int)$_SESSION['userid'], $packagename)) {
			Error("You already have a package named <b>" . htmlspecialchars($packagename) . "</b>. The package was not created.");
			return false;
		}

		/* insert the new package */
		$sqlstring = "insert into packages (user_id, package_date, package_name, package_desc, package_subjectdirformat, package_studydirformat, package_seriesdirformat, package_dataformat, package_license, package_readme, package_changes, package_notes) values (?, now(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
		$params = array((int)$_SESSION['userid'], (string)$packagename, (string)$packagedesc, (string)$subjectdirformat, (string)$studydirformat, (string)$seriesdirformat, (string)$packageformat, (string)$license, (string)$readme, (string)$changes, (string)$notes);
		/* MySQLiBoundQuery() returns false for a successful insert, so check the new row's ID */
		PkgQuery($sqlstring, $params, __LINE__, $affected, $newpackageid);
		if ((int)$newpackageid < 1) {
			Error("Unable to create package <b>" . htmlspecialchars($packagename) . "</b>");
			return false;
		}

		Notice(htmlspecialchars($packagename) . " created");
		return true;
	}


	/* -------------------------------------------- */
	/* ------- DeletePackage ---------------------- */
	/* -------------------------------------------- */
	//function DeletePackage($packageid) {
	//	if (!ValidID($packageid,'Package ID')) { return; }
		
	//	$sqlstring = "delete from packages where package_id = $packageid";
	//	$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
	//	
	//	Notice("Package deleted");
	//}	


	/* -------------------------------------------- */
	/* ------- BackfillPackageAltUID -------------- */
	/* -------------------------------------------- */
	/* store the enrollment's primary alternate UID on this package's package_enrollments row. Scoped
	   to this package, and only written when the stored value differs */
	function BackfillPackageAltUID($packageid, $enrollmentid, $altuid) {
		$sqlstring = "update package_enrollments set package_subjectid = ? where package_id = ? and enrollment_id = ? and (package_subjectid is null or package_subjectid <> ?)";
		PkgQuery($sqlstring, array((string)$altuid, (int)$packageid, (int)$enrollmentid, (string)$altuid), __LINE__);
	}


	/* -------------------------------------------- */
	/* ------- DisplayPackage --------------------- */
	/* -------------------------------------------- */
	function DisplayPackage($packageid) {
		ShowFlashMessage(); /* show any message from a mutating action that redirected here (PRG) */

		if (!ValidID($packageid,'Package ID')) { return; }
		$packageid = (int)$packageid;

		/* missing objects are not pruned here. On a large package the prune joins every package
		   object to its subject, which made opening the package slow. The user prunes on demand
		   from the Operations section (PrunePackage), and ExportPackage() prunes before export */

		/* declare variables */
		$subjects = array();
		$observations = array();
		$interventions = array();
		$analyses = array();
		$experiments = array();
		$pipelines = array();
		$datadictionaries = array();
		$groupanalyses = array();
		$msgs = array();
		$seriesRowData = array();
		$missingSeries = array(); /* package_series rows whose series no longer exists, listed so they can be removed */
		$observationRowData = array();
		$numseries = 0;
		$numobservations = 0;
		$numinterventions = 0;
		$numexperiments = 0;
		$numpipelines = 0;
		$numanalysis = 0;
		$totalbytes = 0;
		$totalfiles = 0;
		$totalanalysisfiles = 0;
		$totalanalysisbytes = 0;

		/* get package details */
		$sqlstring = "select * from packages where package_id = ?";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$pkg['createdate'] = date('M j, Y h:ia',strtotime($row['package_date']));
		$pkg['name'] = $row['package_name'];
		$pkg['desc'] = $row['package_desc'];
		$pkg['subjectDirFormat'] = $row['package_subjectdirformat'];
		$pkg['studyDirFormat'] = $row['package_studydirformat'];
		$pkg['seriesDirFormat'] = $row['package_seriesdirformat'];
		$pkg['dataFormat'] = $row['package_dataformat'];
		$pkg['license'] = $row['package_license'];
		$pkg['readme'] = $row['package_readme'];
		$pkg['changes'] = $row['package_changes'];
		$pkg['notes'] = $row['package_notes'];
		
		MarkTime("Getting enrollment data");

		/* Everything below is fetched with a fixed number of set-based queries. A package can hold
		   tens of thousands of objects, and the old per-row lookups (GetSeriesInfo, GetEnrollmentInfo,
		   GetStudyInfo) cost one to three queries per object */

		/* uid => primary alternate UID, shown in the series grid */
		$altIDMapping = array();

		/* every enrollment in the package, with its subject and primary alternate UID, in one query */
		$seenenrollments = array();
		$sqlstring = "select pe.enrollment_id, pe.package_subjectid, s.uid, sa.altuid from package_enrollments pe left join enrollment e on pe.enrollment_id = e.enrollment_id left join subjects s on e.subject_id = s.subject_id left join subject_altuid sa on sa.subject_id = e.subject_id and sa.enrollment_id = pe.enrollment_id and sa.isprimary = 1 where pe.package_id = ? order by pe.packageenrollment_id";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$enrollmentid = (int)$row['enrollment_id'];
			/* an enrollment with more than one primary alternate UID returns more than one row; use the first */
			if (isset($seenenrollments[$enrollmentid]))
				continue;
			$seenenrollments[$enrollmentid] = true;

			$uid = (string)($row['uid'] ?? '');
			$altuid = trim((string)($row['altuid'] ?? ''));

			/* the subject is part of the package even if none of its series are. Its studies and
			   series are filled in by the series loop below */
			if (($uid != "") && (!isset($subjects[$uid])))
				$subjects[$uid] = array();

			/* update the package_enrollment table with the alternate UID specific to this enrollment (this fixes packages before the primary alt uid was used) */
			if ($altuid != "") {
				$altIDMapping[$uid] = $altuid;
				if ($altuid != (string)($row['package_subjectid'] ?? ''))
					BackfillPackageAltUID($packageid, $enrollmentid, $altuid);
			}
		}

		MarkTime("Getting series data");
		/* get series data, one query per modality */
		$totalbytes = 0;
		$totalfiles = 0;
		$altuidlookup = array(); /* uid => enrollment_id, for series subjects with no alternate UID yet */
		list($modalities, $invalidmodalities) = GetPackageSeriesModalities($packageid);

		/* series whose modality has no <modality>_series table can't be looked up. They are pruned
		   when the package is opened, so this is normally empty */
		if (count($invalidmodalities) > 0) {
			$sqlstring = "select packageseries_id, series_id, modality from package_series where package_id = ? and modality in (" . InPlaceholders($invalidmodalities) . ")";
			$result = PkgQuery($sqlstring, array_merge(array($packageid), $invalidmodalities), __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$seriesid = (int)$row['series_id'];
				/* not a series, so it is left out of the series grid. Prune (Operations) removes it */
				$msgs[] = "Series with series_id [$seriesid] has an unrecognized modality [" . htmlspecialchars($row['modality'] ?? '') . "]. Use <b>Prune</b> in the Operations section to remove it";
			}
		}

		foreach ($modalities as $modality) {
			/* not every series table has a numfiles column */
			$numfilescol = (SeriesTableHasColumn($modality, "numfiles") ? "x.numfiles" : "null");
			$desccol = (SeriesTableHasColumn($modality, "series_desc") ? "x.series_desc" : "null");
			$datetimecol = (SeriesTableHasColumn($modality, "series_datetime") ? "x.series_datetime" : "null");
			$sqlstring = "select ps.packageseries_id, ps.series_id, x.series_num, x.series_size, $numfilescol 'numfiles', $desccol 'series_desc', $datetimecol 'series_datetime', st.study_num, st.study_datetime, st.study_modality, st.enrollment_id, s.uid, p.project_name from package_series ps left join $modality" . "_series x on ps.series_id = x.$modality" . "series_id left join studies st on x.study_id = st.study_id left join enrollment e on st.enrollment_id = e.enrollment_id left join subjects s on e.subject_id = s.subject_id left join projects p on e.project_id = p.project_id where ps.package_id = ? and ps.modality = ?";
			$result = PkgQuery($sqlstring, array($packageid, $modality), __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$packageseriesid = (int)$row['packageseries_id'];
				$seriesid = (int)$row['series_id'];
				$uid = (string)($row['uid'] ?? '');

				/* a blank UID means the series (or its study/subject) was deleted */
				if ($uid == "") {
					$msgs[] = "Series with series_id [$seriesid] (" . htmlspecialchars($modality) . ") no longer exists";
					$missingSeries[] = array("id" => $packageseriesid, "uid" => "(missing)", "studynum" => "", "seriesnum" => "series_id $seriesid", "modality" => strtoupper($modality), "seriesdesc" => "", "seriesdatetime" => "");
					continue;
				}

				/* one grid row per package_series row. The modality is the series table's, not the study's */
				$seriesRowData[] = array(
					"id" => $packageseriesid,
					"uid" => $uid,
					"studynum" => (string)($row['study_num'] ?? ''),
					"seriesnum" => (string)($row['series_num'] ?? ''),
					"modality" => strtoupper($modality),
					"seriesdesc" => (string)($row['series_desc'] ?? ''),
					"seriesdatetime" => (string)($row['series_datetime'] ?? '')
				);

				/* the grid shows the study's modality, as it did when this used GetSeriesInfo() */
				$studynum = $row['study_num'];
				$studymodality = (string)($row['study_modality'] ?? '');
				$seriesnum = $row['series_num'];
				$subjects[$uid][$studynum][$studymodality][$seriesnum]['objectid'] = $packageseriesid;
				$subjects[$uid][$studynum][$studymodality][$seriesnum]['seriesid'] = $seriesid;
				$subjects[$uid][$studynum][$studymodality][$seriesnum]['studydatetime'] = $row['study_datetime'];
				$subjects[$uid][$studynum][$studymodality][$seriesnum]['projectname'] = $row['project_name'];
				$totalbytes += (float)($row['series_size'] ?? 0);
				$totalfiles += (int)($row['numfiles'] ?? 0);

				if ((!isset($altIDMapping[$uid]) || $altIDMapping[$uid] == "" || $altIDMapping[$uid] == $uid) && (!isset($altuidlookup[$uid])))
					$altuidlookup[$uid] = (int)$row['enrollment_id'];
			}
		}

		/* subjects whose series are in the package but whose enrollment had no alternate UID above.
		   Look up the primary alternate UID of each series' enrollment, in one query. (No backfill
		   is needed here: BackfillPackageAltUID only updates package_enrollments rows, and every
		   one of those was handled by the enrollment loop) */
		$lookupenrollmentids = CleanIDs(array_values($altuidlookup));
		if (count($lookupenrollmentids) > 0) {
			$altuidbyenrollment = array();
			$sqlstring = "select sa.enrollment_id, sa.altuid from subject_altuid sa inner join enrollment e on sa.enrollment_id = e.enrollment_id and sa.subject_id = e.subject_id where sa.isprimary = 1 and sa.enrollment_id in (" . InPlaceholders($lookupenrollmentids) . ")";
			$result = PkgQuery($sqlstring, $lookupenrollmentids, __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$enrollmentid = (int)$row['enrollment_id'];
				$altuid = trim((string)($row['altuid'] ?? ''));
				if ((!isset($altuidbyenrollment[$enrollmentid])) && ($altuid != ""))
					$altuidbyenrollment[$enrollmentid] = $altuid;
			}
			foreach ($altuidlookup as $uid => $enrollmentid) {
				if (isset($altuidbyenrollment[$enrollmentid]))
					$altIDMapping[$uid] = $altuidbyenrollment[$enrollmentid];
			}
		}

		MarkTime("Getting observation data");
		/* get observations. the total is counted separately from the rows that are listed, because
		   a package can hold hundreds of thousands of observations and every listed row is written
		   into the grid as javascript. Only the first OBSERVATION_DISPLAY_LIMIT are listed; the
		   count above the grid always reflects the true total */
		$sqlstring = "select count(*) 'count' from package_observations where package_id = ?";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$numobservations = $row['count'];

		$sqlstring = "select a.packageobservation_id, b.observation_id, b.observation_name, b.observation_value, b.observation_startdate, e.uid from package_observations a left join observations b on a.observation_id = b.observation_id left join enrollment d on b.enrollment_id = d.enrollment_id left join subjects e on d.subject_id = e.subject_id where a.package_id = ? order by a.packageobservation_id limit ?";
		$result = PkgQuery($sqlstring, array($packageid, OBSERVATION_DISPLAY_LIMIT), __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$uid = $row['uid'];
			$objectid = $row['packageobservation_id'];
			$observations[$uid][$objectid]['observationid'] = $row['observation_id'];
			$observations[$uid][$objectid]['name'] = $row['observation_name'];
			$observations[$uid][$objectid]['value'] = $row['observation_value'];
			$observations[$uid][$objectid]['startdate'] = $row['observation_startdate'];
		}
		$numobservationslisted = 0;
		foreach ($observations as $uid => $objects) {
			$numobservationslisted += count($objects);
		}

		MarkTime("Getting intervention data");
		/* get interventions. The subject comes from the joins, so no per-row lookups are needed */
		$sqlstring = "select a.packageintervention_id, a.intervention_id, b.intervention_name, b.startdate, e.uid from package_interventions a left join interventions b on a.intervention_id = b.intervention_id left join enrollment d on b.enrollment_id = d.enrollment_id left join subjects e on d.subject_id = e.subject_id where a.package_id = ?";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		$numinterventions = mysqli_num_rows($result);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$uid = $row['uid'];
			$objectid = $row['packageintervention_id'];
			$interventions[$uid][$objectid]['interventionid'] = $row['intervention_id'];
			$interventions[$uid][$objectid]['name'] = $row['intervention_name'];
			$interventions[$uid][$objectid]['startdate'] = $row['startdate'];
		}
		
		MarkTime("Getting experiment data");
		/* get experiments */
		/* select the package row's experiment_id explicitly: with "select *" the left-joined
		   b.experiment_id (null for a deleted experiment) overwrote it, so every deleted experiment
		   collapsed into one blank-keyed row */
		$sqlstring = "select a.packageexperiment_id, a.experiment_id, b.experiment_id 'existingid', b.exp_name, b.exp_version, b.exp_desc, b.exp_createdate, b.exp_creator from package_experiments a left join experiments b on a.experiment_id = b.experiment_id where a.package_id = ?";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$packageexperimentid = $row['packageexperiment_id'];
			$experimentid = (int)$row['experiment_id'];
			$experiments[$experimentid]['exists'] = (is_null($row['existingid']) ? 0 : 1);
			if (is_null($row['existingid']))
				$msgs[] = "Experiment with experiment_id [$experimentid] no longer exists";
			$experiments[$experimentid]['objectid'] = $packageexperimentid;
			$experiments[$experimentid]['name'] = $row['exp_name'];
			$experiments[$experimentid]['version'] = $row['exp_version'];
			$experiments[$experimentid]['desc'] = $row['exp_desc'];
			$experiments[$experimentid]['createdate'] = $row['exp_createdate'];
			$experiments[$experimentid]['creator'] = $row['exp_creator'];
		}
		$numexperiments = count($experiments);
		
		MarkTime("Getting pipeline data");
		/* get pipelines */
		/* select the package row's pipeline_id explicitly, for the same reason as experiments above */
		$sqlstring = "select a.packagepipeline_id, a.pipeline_id, b.pipeline_id 'existingid', b.pipeline_name, b.pipeline_version, b.pipeline_desc, b.pipeline_createdate from package_pipelines a left join pipelines b on a.pipeline_id = b.pipeline_id where a.package_id = ?";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$packagepipelineid = $row['packagepipeline_id'];
			$pipelineid = (int)$row['pipeline_id'];
			$pipelines[$pipelineid]['exists'] = (is_null($row['existingid']) ? 0 : 1);
			if (is_null($row['existingid']))
				$msgs[] = "Pipeline with pipeline_id [$pipelineid] no longer exists";
			$pipelines[$pipelineid]['objectid'] = $packagepipelineid;
			$pipelines[$pipelineid]['name'] = $row['pipeline_name'];
			$pipelines[$pipelineid]['version'] = $row['pipeline_version'];
			$pipelines[$pipelineid]['desc'] = $row['pipeline_desc'];
			$pipelines[$pipelineid]['createdate'] = $row['pipeline_createdate'];
		}
		$numpipelines = count($pipelines);

		MarkTime("Getting analysis data");
		/* get analysis. The subject comes from the joins (formerly GetStudyInfo() per row) */
		$totalanalysisfiles = 0;
		$totalanalysisbytes = 0;
		$sqlstring = "select a.packageanalysis_id, a.analysis_id, b.analysis_startdate, b.analysis_status, b.analysis_disksize, b.analysis_numfiles, c.study_id, c.study_num, d.pipeline_name, s.uid 'subjectuid' from package_analyses a left join analysis b on a.analysis_id = b.analysis_id left join studies c on b.study_id = c.study_id left join pipelines d on b.pipeline_id = d.pipeline_id left join enrollment en on c.enrollment_id = en.enrollment_id left join subjects s on en.subject_id = s.subject_id where a.package_id = ?";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		$numanalysis = mysqli_num_rows($result);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			/* an analysis (or its study) that no longer exists has no subject */
			$exists = 1;
			$uid = "(missing)";
			if (($row['study_id'] ?? '') == "")  {
				$msgs[] = "Analysis with analysis_id [" . (int)$row['analysis_id'] . "] no longer exists";
				$exists = 0;
			}
			else {
				$uid = (string)($row['subjectuid'] ?? '');
			}

			$objectid = $row['packageanalysis_id'];
			$analyses[$uid][$objectid]['analysisid'] = $row['analysis_id'];
			$analyses[$uid][$objectid]['studynum'] = $row['study_num'];
			$analyses[$uid][$objectid]['name'] = $row['pipeline_name'];
			$analyses[$uid][$objectid]['date'] = $row['analysis_startdate'];
			$analyses[$uid][$objectid]['status'] = $row['analysis_status'];
			$analyses[$uid][$objectid]['disksize'] = $row['analysis_disksize'];
			$analyses[$uid][$objectid]['numfiles'] = $row['analysis_numfiles'];
			$analyses[$uid][$objectid]['exists'] = $exists;
			
			$totalanalysisfiles += (int)($row['analysis_numfiles'] ?? 0);
			$totalanalysisbytes += (float)($row['analysis_disksize'] ?? 0);
		}

		//PrintVariable($altIDMapping);
		
		/* get counts of all of the data objects */
		$numsubjects = count($subjects);
		$numstudies = 0;
		//$numobservations = 0;
		//$numinterventions = 0;
		$numdatadict = count($datadictionaries);
		$numgroupanalyses = count($groupanalyses);

		foreach ($subjects as $uid => $studies) {
			if ($uid != "") {
				$numstudies += count($studies);
				foreach ($studies as $studynum => $modalities) {
					foreach ($modalities as $modality => $series) {
						$numseries += count($series);
					}
				}
			}
		}
		
		if (count($msgs) > 0) {
			?>
			<div class="ui fluid container" style="padding: 0 2%">
				<div class="ui info message">
					<i class="close icon"></i>
					<div class="header">
						<i class="exclamation circle icon"></i> Package Issues
					</div>
					<br>
					<p><b>Some objects in this package could not be displayed</b> The package manager creates pointers to existing data within NiDB until a squirrel package is exported. Objects deleted from NiDB are removed from the package automatically when it is opened; the objects below could not be resolved and can be removed manually.
					<ul class="list">
						<? foreach ($msgs as $msg) {
							echo "<li>$msg\n";
						} ?>
					</ul>
					</p>
				</div>
			</div>
			<br>
			<?
		}
		
		?>
		<? MarkTime("Before including AGgrid"); ?>

		<!-- ag-grid v36 uses the Theming API (styles injected by the JS); no CSS import or theme class needed -->
		<script src="https://cdn.jsdelivr.net/npm/ag-grid-community@36/dist/ag-grid-community.min.js"></script>

		<? MarkTime("After including AGgrid"); ?>

		<script type="text/javascript">
			/* adds an "Export as CSV" button above an ag-grid and an "N <objects> selected" count below
			   it. The CSV holds the visible columns of every row that passes the current filter */
			function addPackageGridControls(api, gridDiv, singular, plural) {
				const pkgname = <?=json_encode((string)($pkg['name'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)?>;
				const filename = (pkgname + "-" + plural).replace(/[^A-Za-z0-9._-]+/g, "_") + ".csv";

				const top = document.createElement("div");
				top.style.cssText = "display: flex; justify-content: flex-end; margin-bottom: 5px";
				const button = document.createElement("button");
				button.type = "button"; /* these grids are inside forms; don't submit them */
				button.className = "ui tiny basic button";
				button.innerHTML = '<i class="download icon"></i>Export as CSV';
				button.addEventListener("click", function () { api.exportDataAsCsv({ fileName: filename }); });
				top.appendChild(button);
				gridDiv.parentNode.insertBefore(top, gridDiv);

				const bottom = document.createElement("div");
				bottom.className = "ui small grey text";
				bottom.style.cssText = "display: block; margin-top: 4px";
				gridDiv.parentNode.insertBefore(bottom, gridDiv.nextSibling);
				function updateCount() {
					const n = api.getSelectedNodes().length;
					bottom.textContent = n.toLocaleString() + " " + ((n == 1) ? singular : plural) + " selected";
				}
				api.addEventListener("selectionChanged", updateCount);
				updateCount();
			}
		</script>

		<!-- fluid rather than "ui container", so the package fills most of the page width -->
		<div class="ui fluid container" style="padding: 0 2%">
			<div class="ui top attached raised segment">
				<div class="ui header">
					<img src="images/squirrel-icon-64.png"></img>
					<h2 class="content"><?=htmlspecialchars($pkg['name'] ?? '')?></h2>
					<div class="sub header"><?=htmlspecialchars($pkg['desc'] ?? '')?></div>
				</div>
			</div>
			
			<script>
				/* open the tab named in the URL #hash (package map links, or a bookmarked tab) */
				function showTabFromHash() {
					var tab = location.hash.substring(1);
					if ((tab != "") && ($('.tabular.menu .item[data-tab="' + tab + '"]').length > 0))
						$('.tabular.menu .item').tab('change tab', tab);
				}

				$(document).ready(function() {
					$('.menu .item').tab();
					$('.tabular.menu .item').tab({
						/* keep the #hash in sync with the visible tab. replaceState doesn't fire
						   hashchange, so clicking the same map node again still changes the hash
						   (and switches the tab) after the user changed tabs from the menu */
						onVisible: function(tabPath) { history.replaceState(null, "", "#" + tabPath); }
					});
					$(window).on('hashchange', showTabFromHash);
					showTabFromHash();
				});
			</script>
			<style>
				.item2.active { background-color: #333 !important; color: #fff !important; }
				td.a { font-weight: bold; }
				td.b {
					max-width: 100px;
					overflow: hidden;
					text-overflow: ellipsis;
					white-space: nowrap;
				}
			</style>
			
			<!-- tab menu -->
			<div class="ui attached large tabular menu">
				<a class="active item item2" data-tab="overview"><i class="grey box open icon"></i>Package overview</a>
				<a class="item item2" data-tab="subjects"><i class="grey user icon"></i> Subjects & Data</a>
				<a class="item item2" data-tab="observations"><i class="grey clipboard icon"></i> Observations</a>
				<a class="item item2" data-tab="interventions"><i class="grey pills icon"></i> Interventions</a>
				<a class="item item2" data-tab="analysis">Analysis</a>
				<a class="item item2" data-tab="experiments">Experiments</a>
				<a class="item item2" data-tab="pipelines">Pipelines</a>
				<a class="item item2" data-tab="datadict"><i class="grey book icon"></i>Data dictionary</a>
			</div>

			<!-- package overview tab -->
			<div class="ui bottom attached active tab raised segment" data-tab="overview">
				<div class="ui grid">
					<div class="ui five wide column">
						<div class="ui top attached segment" style="background-color: #eee">
							<div class="ui two column grid">
								<div class="ui left aligned column">
									<b>Package details</b>
								</div>
								<div class="ui right aligned column">
									<a href="packages.php?action=editform&packageid=<?=$packageid?>"><i class="pen icon"></i>Edit</a>
								</div>
							</div>
						</div>
						<table class="ui bottom attached table">
							<tr>
								<td class="a">Name</td>
								<td><?=htmlspecialchars($pkg['name'] ?? '')?></td>
							</tr>
							<tr>
								<td class="a">Description</td>
								<td><?=htmlspecialchars($pkg['desc'] ?? '')?></td>
							</tr>
							<tr>
								<td class="a">Date</td>
								<td><?=htmlspecialchars($pkg['createdate'] ?? '')?></td>
							</tr>
							<tr>
								<td class="a">Subject dir format</td>
								<td><?=htmlspecialchars($pkg['subjectDirFormat'] ?? '')?></td>
							</tr>
							<tr>
								<td class="a">Study dir format</td>
								<td><?=htmlspecialchars($pkg['studyDirFormat'] ?? '')?></td>
							</tr>
							<tr>
								<td class="a">Series dir format</td>
								<td><?=htmlspecialchars($pkg['seriesDirFormat'] ?? '')?></td>
							</tr>
							<tr>
								<td class="a">Data format</td>
								<td><?=htmlspecialchars($pkg['dataFormat'] ?? '')?></td>
							</tr>
							<tr>
								<td class="a">License</td>
								<td class="b"><?=htmlspecialchars($pkg['license'] ?? '')?></td>
							</tr>
							<tr>
								<td class="a">Readme</td>
								<td class="b"><?=htmlspecialchars($pkg['readme'] ?? '')?></td>
							</tr>
							<tr>
								<td class="a">Changes</td>
								<td class="b"><?=htmlspecialchars($pkg['changes'] ?? '')?></td>
							</tr>
							<tr>
								<td class="a">Notes</td>
								<td class="b"><?=htmlspecialchars($pkg['notes'] ?? '')?></td>
							</tr>
						</table>
					</div>
					<div class="ui eleven wide column">
						<div class="ui top attached segment" style="background-color: #eee">
							<b>Package map</b>
						</div>
						<div class="ui bottom attached center aligned segment">
						<script type="module">
							import mermaid from 'https://cdn.jsdelivr.net/npm/mermaid@10/dist/mermaid.esm.min.mjs';
						</script>
						
						<?
							if ($numsubjects > 0) { $subjcolor = "fill:#ffe500,stroke:#444,stroke-width:4px"; $subjtext = "subjects ($numsubjects)"; } else { $subjcolor = "fill:#fff,stroke:#aaa,color:#999,stroke-width:4px"; $subjtext = "subjects"; }
							if ($numstudies > 0) { $studcolor = "fill:#ffe500,stroke:#444,stroke-width:4px"; $studtext = "studies ($numstudies)"; } else { $studcolor = "fill:#fff,stroke:#aaa,color:#999,stroke-width:4px"; $studtext = "studies"; }
							if ($numseries > 0) { $sercolor = "fill:#ffe500,stroke:#444,stroke-width:4px"; $sertext = "series ($numseries)"; } else { $sercolor = "fill:#fff,stroke:#aaa,color:#999,stroke-width:4px"; $sertext = "series"; }
							if ($numexperiments > 0) { $expcolor = "fill:#FFFFCC,stroke:#444,stroke-width:1px"; $exptext = "experiments ($numexperiments)"; } else { $expcolor = "fill:#fff,stroke:#aaa,color:#999,stroke-width:1px"; $exptext = "experiments"; }
							if ($numpipelines > 0) { $pipecolor = "fill:#FFFFCC,stroke:#444,stroke-width:1px"; $pipetext = "pipelines ($numpipelines)"; } else { $pipecolor = "fill:#fff,stroke:#aaa,color:#999,stroke-width:1px"; $pipetext = "pipelines"; }
							//if ($numdatadict > 0) { $dictcolor = "fill:#FFFFCC,stroke:#444,stroke-width:1px"; $dicttext = "data-dictionary ($numdatadict)"; } else { $dictcolor = "fill:#fff,stroke:#aaa,color:#999,stroke-width:1px"; $dicttext = "data-dictionary"; }
							if ($numanalysis > 0) { $analysiscolor = "fill:#FFFFCC,stroke:#444,stroke-width:1px"; $analysistext = "analysis ($numanalysis)"; } else { $analysiscolor = "fill:#fff,stroke:#aaa,color:#999,stroke-width:1px"; $analysistext = "analysis"; }
							if ($numgroupanalyses > 0) { $groupanalysiscolor = "fill:#FFFFCC,stroke:#444,stroke-width:1px"; $groupanalysistext = "group-analysis ($numgroupanalyses)"; } else { $groupanalysiscolor = "fill:#fff,stroke:#aaa,color:#999,stroke-width:1px"; $groupanalysistext = "group-analysis"; }
							if ($numobservations > 0) { $meascolor = "fill:#FFFFCC,stroke:#444,stroke-width:1px"; $meastext = "observations ($numobservations)"; } else { $meascolor = "fill:#fff,stroke:#aaa,color:#999,stroke-width:1px"; $meastext = "observations"; }
							if ($numinterventions > 0) { $interventioncolor = "fill:#FFFFCC,stroke:#444,stroke-width:1px"; $interventiontext = "interventions ($numinterventions)"; } else { $interventioncolor = "fill:#fff,stroke:#aaa,color:#999,stroke-width:1px"; $interventiontext = "interventions"; }
							
						?>
						
						<pre class="mermaid">
							graph LR
								%%root-->package(details);
								data-->subjects("<?=$subjtext?>");
								root-->pipelines("<?=$pipetext?>");
								root-->experiments("<?=$exptext?>");
								%%root-->datadict("<?=$dicttext?>");
								root(package)-->data(data);
								data-->groupanalysis("<?=$groupanalysistext?>");
								subjects-->studies("<?=$studtext?>");
								subjects-->observations("<?=$meastext?>");
								subjects-->interventions("<?=$interventiontext?>");
								studies-->series("<?=$sertext?>");
								studies-->analysis("<?=$analysistext?>");
								
								click root href "packages.php?action=editform&packageid=<?=$packageid?>"
								%% these switch tabs on this page. showTabFromHash() handles the #hash
								click data href "#subjects"
								click subjects href "#subjects"
								click studies href "#subjects"
								click series href "#subjects"
								click observations href "#observations"
								click interventions href "#interventions"
								click analysis href "#analysis"
								click experiments href "#experiments"
								click pipelines href "#pipelines"
								
								style pipelines <?=$pipecolor?>;
								style experiments <?=$expcolor?>;
								%%style datadict <?=$dictcolor?>;
								style groupanalysis <?=$groupanalysiscolor?>;
								style observations <?=$meascolor?>;
								style interventions <?=$interventioncolor?>;
								style analysis <?=$analysiscolor?>;
								style subjects <?=$subjcolor?>;
								style studies <?=$studcolor?>;
								style series <?=$sercolor?>;
								style root fill:#fff, stroke:#666;
								%%style package fill:#fff, stroke:#666;
								style data fill:#fff, stroke:#666;
						</pre>
						</div>
					</div>

					<!-- operations -->
					<div class="ui sixteen wide column">
						<div class="ui segment">
							<h3>Operations</h3>
							
							<!-- export on the left, package maintenance operations on the right -->
							<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1em">
								<form method="post" action="packages.php" style="display: inline">
									<input type="hidden" name="action" value="export">
									<input type="hidden" name="packageid" value="<?=$packageid?>">
									<?=CSRFTokenField()?>
									<button type="submit" class="ui green button"><i class="box open icon"></i>Export Package</button>
								</form>
								<div>
									<form method="post" action="packages.php" style="display: inline" onsubmit="return confirm('Remove objects from this package that no longer exist in NiDB (the object was deleted, or the subject it belongs to was deleted)? This can take a while on a large package.')">
										<input type="hidden" name="action" value="prunepackage">
										<input type="hidden" name="packageid" value="<?=$packageid?>">
										<?=CSRFTokenField()?>
										<button type="submit" class="ui basic button" title="Remove pointers to objects that were deleted from NiDB"><i class="broom icon"></i> Prune missing objects</button>
									</form>

									<form method="post" action="packages.php" style="display: inline" onsubmit="return confirm('Split this package into one package per modality? Series, and the analyses of their studies, will be moved out of this package.')">
										<input type="hidden" name="action" value="splitmodality">
										<input type="hidden" name="packageid" value="<?=$packageid?>">
										<?=CSRFTokenField()?>
										<button type="submit" class="ui basic primary button"><i class="expand alternate icon"></i> Split by modality</button>
									</form>

									<form method="post" action="packages.php" style="display: inline" onsubmit="return confirm('Permanently delete this package? The imaging data itself is not deleted, only the package that references it, and its exported .sqrl files.')">
										<input type="hidden" name="action" value="deletepackage">
										<input type="hidden" name="packageid" value="<?=$packageid?>">
										<?=CSRFTokenField()?>
										<button type="submit" class="ui basic red button"><i class="trash alternate outline icon"></i> Delete package</button>
									</form>
								</div>
							</div>
							<? if (CanCreatePublicDownloads()) { ?>
							<div class="ui accordion">
								<div class="title">
									<i class="dropdown icon"></i>
									Export to a public dataset
								</div>
								<div class="content">
									<form method="post" action="packages.php" class="ui form" style="max-width: 600px">
										<input type="hidden" name="action" value="exportpublic">
										<input type="hidden" name="packageid" value="<?=$packageid?>">
										<?=CSRFTokenField()?>
										<p>Export this package as a squirrel package and add it as a download to a public dataset. Users who can access the dataset can download it from the <b>Available Datasets</b> page once the export is complete</p>
										<? PublicDownloadExportFields(); ?>
										<button type="submit" class="ui green button"><i class="database icon"></i> Export to public dataset</button>
									</form>
								</div>
							</div>
							<? } ?>
							<div class="ui accordion">
								<div class="title">
									<i class="dropdown icon"></i>
									Previous exports
								</div>
								<div class="content">
									<ul>
									<?
										$sqlstring = "select distinct a.* from exports a left join exportseries b on a.export_id = b.export_id where b.package_id = ? order by a.submitdate desc";
										$result = PkgQuery($sqlstring, array($packageid), __LINE__);
										while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
											$exportid = (int)$row['export_id'];
											$startdate = $row['startdate'];
											$submitdate = $row['submitdate'];
											$completeddate = $row['completedate'];
											$status = $row['status'];

											/* package exports are written to [downloaddir]/NiDB-Squirrel-<exportid>.sqrl and
											   served by getfile.php, which checks package ownership */
											$sqrlfile = GetExportDir('web', 'package') . "/NiDB-Squirrel-$exportid.sqrl";
											?>
											<li><b>Submitted</b> <?=$submitdate?> - <b>Status</b> <?=htmlspecialchars($status ?? '')?>
											<?
											if (($row['destinationtype'] ?? '') == 'publicdownload') {
												?> - <span class="ui grey text">added to a public dataset</span><?
											}
											elseif (($row['filetype'] == 'package') && ($status == 'complete')) {
												if (is_file($sqrlfile)) {
													?> - <a href="getfile.php?exportid=<?=$exportid?>" title="Download squirrel package"><i class="download icon"></i>Download .sqrl</a> <span class="ui grey text">(<?=HumanReadableFilesize(filesize($sqrlfile))?>)</span><?
												}
												else {
													?> - <span class="ui grey text">export file no longer exists</span><?
												}
											}
											?>
											</li>
											<?
										}
									?>
									</ul>
								</div>
							</div>

						</div>
					</div>
				</div>
			</div>

			<!-- subjects tab -->
			<div class="ui bottom attached tab raised segment" data-tab="subjects">
			
				<div class="ui message">
					<div class="content">
						<div class="header">
							Object summary
						</div>
						<?=$numsubjects?> Subjects, <?=$numstudies?> Studies, <?=$numseries?> Series<br>
						<?=$totalfiles?> files, <?=HumanReadableFileSize($totalbytes)?>
					</div>				
				</div>
				
				<!-- subjects list. Removing a subject also removes all of its data from the package. The
				     observation counts are slow on large packages, so they are fetched (from the
				     subjectobservationcounts endpoint at the top of this file) the first time the list is opened -->
				<?
					$packagesubjects = GetPackageSubjects($packageid, false);
					$subjectRowData = array();
					foreach ($packagesubjects as $enrollmentid => $subj) {
						$subjectRowData[] = array(
							"id" => (int)$subj['objectid'], /* package_enrollments row id, which RemoveObject() deletes on */
							"enrollmentid" => (int)$enrollmentid,
							"subjectid" => (int)$subj['subjectid'],
							"uid" => (string)$subj['uid'],
							"altuid" => (string)$subj['altuid'],
							"project" => (string)$subj['projectname'],
							"series" => (int)$subj['series'],
							"observations" => null,
							"interventions" => (int)$subj['interventions'],
							"analyses" => (int)$subj['analyses']
						);
					}
				?>
				<div class="ui accordion">
					<div class="title" id="packageSubjectsTitle">
						<i class="dropdown icon"></i>
						<b>Subjects (<?=count($packagesubjects)?>)</b> &nbsp; <span class="ui grey text">view or remove subjects</span>
					</div>
					<div class="content">
					<? if (count($packagesubjects) > 0) { ?>
						<form method="post" action="packages.php" onsubmit="return submitRemoveSubjects()">
						<input type="hidden" name="action" value="removeobject">
						<?=CSRFTokenField()?>
						<input type="hidden" name="objecttype" value="enrollment">
						<input type="hidden" name="packageid" value="<?=$packageid?>">
						<input type="hidden" id="selectedSubjects" name="objectidstodelete">
						<div id="packageSubjectsGrid" style="<?=(count($packagesubjects) > 20) ? 'height: 50vh' : ''?>"></div>
						<br>
						<button type="submit" class="ui orange button"><i class="trash icon"></i>Remove selected subjects and their data</button>
						</form>

						<script type="text/javascript">
							let gridApiSubjects;
							let subjectObservationsRequested = false;

							/* put the selected package_enrollments ids into the form, then confirm */
							function submitRemoveSubjects() {
								var ids = gridApiSubjects.getSelectedRows().map(function (row) { return row.id; });
								if (ids.length < 1) {
									alert("No subjects selected");
									return false;
								}
								document.getElementById("selectedSubjects").value = ids.join(",");
								return confirm("Remove the " + ids.length + " selected subjects from this package?\n\nAll of their series, observations, interventions, and analyses will also be removed from the package. Nothing is deleted from NiDB.");
							}

							/* fetch the per-subject observation counts once, and fill in the Observations column */
							function loadSubjectObservationCounts() {
								if (subjectObservationsRequested)
									return;
								subjectObservationsRequested = true;

								fetch("packages.php?action=subjectobservationcounts&packageid=<?=(int)$packageid?>", { credentials: "same-origin" })
									.then(function (response) {
										if (!response.ok)
											throw new Error("HTTP " + response.status);
										return response.json();
									})
									.then(function (counts) {
										gridApiSubjects.forEachNode(function (node) {
											node.data.observations = counts[node.data.enrollmentid] || 0;
										});
										gridApiSubjects.refreshCells({ columns: ["observations"], force: true });
									})
									.catch(function (err) {
										gridApiSubjects.forEachNode(function (node) { node.data.observations = "error"; });
										gridApiSubjects.refreshCells({ columns: ["observations"], force: true });
										console.log("Unable to load observation counts: " + err);
									});
							}

							const numberCol = { type: "rightAligned", filter: "agNumberColumnFilter", width: 130, valueFormatter: function (p) { return (typeof p.value === "number") ? p.value.toLocaleString() : p.value; } };

							const gridOptionsSubjects = {
								columnDefs: [
									{ field: "id", hide: true },
									{ headerName: "UID", field: "uid", cellRenderer: function (p) {
										/* built with the DOM so the UID is never interpreted as HTML */
										var a = document.createElement("a");
										a.href = "subjects.php?id=" + encodeURIComponent(p.data.subjectid);
										a.textContent = p.value;
										return a;
									} },
									{ headerName: "ID", field: "altuid" },
									{ headerName: "Project", field: "project", flex: 1 },
									Object.assign({ headerName: "Series", field: "series" }, numberCol),
									Object.assign({ headerName: "Observations", field: "observations" }, numberCol, {
										valueFormatter: function (p) {
											if (p.value === null) return "loading...";
											return (typeof p.value === "number") ? p.value.toLocaleString() : p.value;
										}
									}),
									Object.assign({ headerName: "Interventions", field: "interventions" }, numberCol),
									Object.assign({ headerName: "Analyses", field: "analyses" }, numberCol)
								],
								rowData: <?=json_encode($subjectRowData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)?>,
								getRowId: function (p) { return String(p.data.id); },
								defaultColDef: { sortable: true, filter: true, resizable: true },
								rowSelection: { mode: "multiRow", checkboxes: true, headerCheckbox: true, enableSelectionWithoutKeys: true },
								<?=(count($packagesubjects) > 20) ? '' : 'domLayout: "autoHeight",'?>
								animateRows: false,
								suppressMovableColumns: true
							};

							$(document).ready(function () {
								gridApiSubjects = agGrid.createGrid(document.getElementById("packageSubjectsGrid"), gridOptionsSubjects);
								addPackageGridControls(gridApiSubjects, document.getElementById("packageSubjectsGrid"), "subject", "subjects");
								/* the counts are only needed once the list is opened */
								$("#packageSubjectsTitle").on("click", loadSubjectObservationCounts);
							});
						</script>
					<? } else { ?>
						No subjects in this package
					<? } ?>
					</div>
				</div>
				<br>

				<!-- This tree view is neat, but not very practical for quickly accessing the data -->
				<!--
				<ul class="tree">
				<?
				/*
				ksort($subjects, SORT_NATURAL);
				foreach ($subjects as $uid =>$studies) {
					if ($uid != "") {
						?><li>
							<details>
								<summary><?=htmlspecialchars($uid ?? '')?></summary>
								<ul><?
						
						ksort($studies, SORT_NATURAL);
						foreach ($studies as $studynum => $modalities) {
							?><li>
								<details>
									<summary><?=htmlspecialchars($studynum ?? '')?></summary>
									<ul><?

							ksort($modalities, SORT_NATURAL);
							foreach ($modalities as $modality => $series) {
								?><li>
									<details>
										<summary><?=htmlspecialchars($modality ?? '')?></summary>
										<ul><?
								
								ksort($series, SORT_NATURAL);
								?>
									<table class="ui basic very compact table">
										<thead>
											<th>UID</th>
											<th>StudyNum</th>
											<th>Modality</th>
											<th>SeriesNum</th>
										</thead>
										<?
										foreach ($series as $seriesnum => $seriesid) {
											?>
											<tr>
												<td><?=htmlspecialchars($uid ?? '')?></td>
												<td><?=htmlspecialchars($studynum ?? '')?></td>
												<td><?=htmlspecialchars($modality ?? '')?></td>
												<td><?=htmlspecialchars($seriesnum ?? '')?></td>
											</tr>
											<?
										}
										?>
									</table>
								</ul></details></li><?
							}
							?></ul></details></li><?
						}
						?></ul></details></li><?
					}
				} */
				?>
				</ul> -->

				<?
				/* sort by subject, study, series number, then modality */
				usort($seriesRowData, function ($x, $y) {
					foreach (array("uid", "studynum", "seriesnum", "modality") as $key) {
						$c = strnatcmp($x[$key], $y[$key]);
						if ($c != 0) return $c;
					}
					return 0;
				});

				/* list missing series last so they can be selected and removed */
				$seriesRowData = array_merge($seriesRowData, $missingSeries);

				/* json_encode rather than hand-built javascript: series descriptions are free
				   text and may contain quotes, backslashes and markup */
				$seriesData = json_encode($seriesRowData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
				?>
				<div class="ui accordion">
					<div class="title">
						<i class="dropdown icon"></i>
						<b>Series (<?=count($seriesRowData)?>)</b> &nbsp; <span class="ui grey text">view or remove series</span>
					</div>
					<div class="content">
					<? if (count($seriesRowData) > 0) { ?>
						<form method="post" action="packages.php">
						<input type="hidden" name="action" value="removeobject">
						<?=CSRFTokenField()?>
						<input type="hidden" name="objecttype" value="series">
						<input type="hidden" name="packageid" value="<?=$packageid?>">
						<input type="hidden" id="selectedSeries" name="objectidstodelete">
						<div id="packageSeriesGrid" style="<?=(count($seriesRowData) > 20) ? 'height: 50vh' : ''?>"></div>
						<br>
						<button type="submit" class="ui orange button" onClick=getSelectedSeries()><i class="trash icon"></i>Remove selected series</button>
						</form>

						<script type="text/javascript">
							let gridApiSeries;

							/* study and series numbers are strings in the row data; sort them as numbers */
							function naturalCompare(a, b) {
								return String(a ?? "").localeCompare(String(b ?? ""), undefined, { numeric: true });
							}

							/* get the selected series prior to form submission (form to remove series from package) */
							function getSelectedSeries() {
								var selectedRows = gridApiSeries.getSelectedRows();
								var selectedRowsString = "";
								selectedRows.forEach(function (selectedRow, index) {
									if (index > 0) {
										selectedRowsString += ",";
									}
									selectedRowsString += selectedRow.id;
								});
								document.getElementById("selectedSeries").value = selectedRowsString;
							}

							// Grid Options are properties passed to the grid
							const gridOptionsSeries = {
								// each entry here represents one column
								columnDefs: [
									{ field: 'id', hide: true },
									{ headerName: "UID", field: "uid", editable: false, width: 130 },
									{ headerName: "Study", field: "studynum", editable: false, width: 90, comparator: naturalCompare },
									{ headerName: "Series", field: "seriesnum", editable: false, width: 90, comparator: naturalCompare },
									{ headerName: "Modality", field: "modality", editable: false, width: 105 },
									{ headerName: "Series Desc", field: "seriesdesc", editable: false, flex: 1, minWidth: 250, tooltipField: "seriesdesc" },
									{ headerName: "Series Date", field: "seriesdatetime", editable: false, width: 170 }
								],

								rowData: <?=$seriesData?>,
						
								// default col def properties get applied to all columns
								defaultColDef: {sortable: true, filter: true, resizable: true},

								rowSelection: { mode: 'multiRow', checkboxes: true, headerCheckbox: true, enableSelectionWithoutKeys: true }, // allow rows to be selected
								<?=(count($seriesRowData) > 20) ? '' : 'domLayout: "autoHeight",'?>
								animateRows: false, // have rows animate to new positions when sorted
								//rowMultiSelectWithClick: true,
								suppressMovableColumns: true
							};

							$( document ).ready(function() {
								// get div to host the grid
								const eGridDiv = document.getElementById("packageSeriesGrid");
								// new grid instance, passing in the hosting DIV and Grid Options
								gridApiSeries = agGrid.createGrid(eGridDiv, gridOptionsSeries);
								addPackageGridControls(gridApiSeries, eGridDiv, "series", "series");
							});
						</script>
					<? } else { ?>
						No series in this package
					<? } ?>
					</div>
				</div>
				
			</div>


			<!-- observations tab -->
			<div class="ui bottom attached tab raised segment" data-tab="observations">

				<div class="ui message">
					<div class="content">
						<div class="header">
							Object summary
						</div>
						<?=$numobservations?> Observations
						<? if ($numobservations > $numobservationslisted) { ?>
							<br><i class="exclamation triangle icon"></i> Showing the first <?=$numobservationslisted?>. Export the package to obtain all <?=$numobservations?>.
						<? } ?>
					</div>
				</div>

				<? if (count($observations) > 0) { ?>
				<script type="text/javascript">
					$(function() {
						$("#selectallobservation").click(function() {
							var checked_status = this.checked;
							$(".allobservation").find("input[type='checkbox']").each(function() {
								this.checked = checked_status;
							});
						});
					});
				</script>
				
				<form method="post" action="packages.php">
				<input type="hidden" name="action" value="removeobject">
				<?=CSRFTokenField()?>
				<input type="hidden" name="objecttype" value="observation">
				<input type="hidden" name="packageid" value="<?=$packageid?>">
				<?
				ksort($observations, SORT_NATURAL);
				foreach ($observations as $uid => $objects) {
					foreach ($objects as $objectid => $observation) {
						/* id must be the package_observations row id, because that is what
						   RemoveObject() deletes on - not the underlying observation_id */
						$observationRowData[] = array(
							"id" => (int)$objectid,
							"uid" => (string)$uid,
							"name" => (string)($observation['name'] ?? ''),
							"value" => (string)($observation['value'] ?? ''),
							"date" => (string)($observation['startdate'] ?? '')
						);
					}
				}
				?>
				<div id="observationsGrid" style="height: 50vh"></div>
				<button type="submit" class="ui orange button" onClick=getSelectedObservations()><i class="trash icon"></i>Remove selected observations</button>
				<input type="hidden" id="selectedObservations" name="objectidstodelete">
				</form>
				
				<?
					/* json_encode rather than hand-built javascript: observation names and values
					   are free text and will contain quotes, backslashes and newlines */
					$observationData = json_encode($observationRowData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
				?>

				<script type="text/javascript">
					let gridApiObservations;

					/* get the selected series prior to form submission (form to remove series from package) */
					function getSelectedObservations() {
						var selectedRows = gridApiObservations.getSelectedRows();
						var selectedRowsString = "";
						selectedRows.forEach(function (selectedRow, index) {
							if (index > 0) {
								selectedRowsString += ",";
							}
							selectedRowsString += selectedRow.id;
						});
						document.getElementById("selectedObservations").value = selectedRowsString;
					}

					// Grid Options are properties passed to the grid
					const gridOptionsObservations = {
						// each entry here represents one column
						columnDefs: [
							{ field: 'id', hide: true },
							{ headerName: "UID", field: "uid", editable: false },
							{ headerName: "Name", field: "name", editable: false },
							{ headerName: "Value", field: "value", editable: false },
							{ headerName: "Date", field: "date", editable: false }
						],

						rowData: <?=$observationData?>,
						
						// default col def properties get applied to all columns
						defaultColDef: {sortable: true, filter: true, resizable: true},

						rowSelection: { mode: 'multiRow', checkboxes: true, headerCheckbox: true, enableSelectionWithoutKeys: true }, // allow rows to be selected
						animateRows: false, // have rows animate to new positions when sorted
						//rowMultiSelectWithClick: true,
						suppressMovableColumns: true
					};

					$( document ).ready(function() {
						// get div to host the grid
						const eGridDiv = document.getElementById("observationsGrid");
						// new grid instance, passing in the hosting DIV and Grid Options
						gridApiObservations = agGrid.createGrid(eGridDiv, gridOptionsObservations);
						addPackageGridControls(gridApiObservations, eGridDiv, "observation", "observations");
					});
				</script>
				
				<? } else { ?>
				No observation objects in this package
				<? } ?>
			</div>

			<?
				/* row data for the ag-grid tables on the interventions, analysis, experiments, and
				   pipelines tabs. "id" is always the package_* row id, which RemoveObject() deletes on */
				$interventionRowData = array();
				ksort($interventions, SORT_NATURAL);
				foreach ($interventions as $uid => $objects) {
					foreach ($objects as $objectid => $intervention) {
						$interventionRowData[] = array(
							"id" => (int)$objectid,
							"uid" => (string)$uid,
							"name" => (string)($intervention['name'] ?? ''),
							"date" => (string)($intervention['startdate'] ?? '')
						);
					}
				}

				$analysisRowData = array();
				ksort($analyses, SORT_NATURAL);
				foreach ($analyses as $uid => $objects) {
					foreach ($objects as $objectid => $analysis) {
						$analysisRowData[] = array(
							"id" => (int)$objectid,
							"exists" => (bool)$analysis['exists'],
							"uid" => (string)$uid,
							"studynum" => (string)($analysis['studynum'] ?? ''),
							"pipeline" => ($analysis['exists'] ? (string)($analysis['name'] ?? '') : "(missing analysis " . (int)$analysis['analysisid'] . ")"),
							"date" => (string)($analysis['date'] ?? ''),
							"status" => (string)($analysis['status'] ?? '')
						);
					}
				}

				$experimentRowData = array();
				foreach ($experiments as $experimentid => $experiment) {
					$experimentRowData[] = array(
						"id" => (int)$experiment['objectid'],
						"exists" => (bool)$experiment['exists'],
						"name" => ($experiment['exists'] ? (string)($experiment['name'] ?? '') : "(missing experiment " . (int)$experimentid . ")"),
						"version" => (string)($experiment['version'] ?? ''),
						"desc" => (string)($experiment['desc'] ?? ''),
						"createdate" => (string)($experiment['createdate'] ?? ''),
						"creator" => (string)($experiment['creator'] ?? '')
					);
				}

				$pipelineRowData = array();
				foreach ($pipelines as $pipelineid => $pipeline) {
					$pipelineRowData[] = array(
						"id" => (int)$pipeline['objectid'],
						"exists" => (bool)$pipeline['exists'],
						"name" => ($pipeline['exists'] ? (string)($pipeline['name'] ?? '') : "(missing pipeline " . (int)$pipelineid . ")"),
						"version" => (string)($pipeline['version'] ?? ''),
						"desc" => (string)($pipeline['desc'] ?? ''),
						"createdate" => (string)($pipeline['createdate'] ?? '')
					);
				}

				$jsonflags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
			?>
			<style>
				/* rows whose underlying object no longer exists in NiDB */
				.pkg-missing-row { background-color: #fff6f6 !important; color: #9f3a38; }
			</style>
			<script type="text/javascript">
				/* shared setup for the remove-object grids below. Each grid sits in a form with a
				   hidden objectidstodelete field; on submit the selected row ids are put into it */
				const packageGrids = {};

				function createPackageGrid(name, singular, plural, columnDefs, rowData) {
					const autoHeight = (rowData.length <= 20);
					const div = document.getElementById(name + "Grid");
					if (!autoHeight)
						div.style.height = "50vh";
					packageGrids[name] = agGrid.createGrid(div, {
						columnDefs: [{ field: "id", hide: true }].concat(columnDefs),
						rowData: rowData,
						getRowId: function (p) { return String(p.data.id); },
						defaultColDef: { sortable: true, filter: true, resizable: true },
						rowSelection: { mode: "multiRow", checkboxes: true, headerCheckbox: true, enableSelectionWithoutKeys: true },
						rowClassRules: { "pkg-missing-row": function (p) { return p.data.exists === false; } },
						domLayout: (autoHeight ? "autoHeight" : "normal"),
						tooltipShowDelay: 500,
						animateRows: false,
						suppressMovableColumns: true
					});
					addPackageGridControls(packageGrids[name], div, singular, plural);
				}

				/* onsubmit handler: label is the plural object name used in the messages */
				function submitPackageGrid(name, label) {
					const ids = packageGrids[name].getSelectedRows().map(function (row) { return row.id; });
					if (ids.length < 1) {
						alert("No " + label + " selected");
						return false;
					}
					document.getElementById(name + "Selected").value = ids.join(",");
					return confirm("Remove the " + ids.length + " selected " + label + " from this package?\n\nNothing is deleted from NiDB.");
				}

				function packageNaturalCompare(a, b) {
					return String(a ?? "").localeCompare(String(b ?? ""), undefined, { numeric: true });
				}
			</script>

			<!-- intervention tab -->
			<div class="ui bottom attached tab raised segment" data-tab="interventions">

				<div class="ui message">
					<div class="content">
						<div class="header">
							Object summary
						</div>
						<?=$numinterventions?> intervention records
					</div>
				</div>

				<? if (count($interventionRowData) > 0) { ?>
				<form method="post" action="packages.php" onsubmit="return submitPackageGrid('interventions', 'interventions')">
				<input type="hidden" name="action" value="removeobject">
				<?=CSRFTokenField()?>
				<input type="hidden" name="objecttype" value="intervention">
				<input type="hidden" name="packageid" value="<?=$packageid?>">
				<input type="hidden" id="interventionsSelected" name="objectidstodelete">
				<div id="interventionsGrid"></div>
				<br>
				<button type="submit" class="ui orange button"><i class="trash icon"></i>Remove selected interventions</button>
				</form>
				<script type="text/javascript">
					$(document).ready(function () {
						createPackageGrid("interventions", "intervention", "interventions", [
							{ headerName: "UID", field: "uid", width: 130 },
							{ headerName: "Intervention", field: "name", flex: 1, minWidth: 250, tooltipField: "name" },
							{ headerName: "Date", field: "date", width: 170 }
						], <?=json_encode($interventionRowData, $jsonflags)?>);
					});
				</script>
				<? } else { ?>
				No intervention objects in this package
				<? } ?>
			</div>

			<!-- analysis tab -->
			<div class="ui bottom attached tab raised segment" data-tab="analysis">

				<div class="ui message">
					<div class="content">
						<div class="header">
							Object summary
						</div>
						<?=$numanalysis?> analyses<br>
						<?=$totalanalysisfiles?> files, <?=HumanReadableFileSize($totalanalysisbytes)?>
					</div>
				</div>

				<? if (count($analysisRowData) > 0) { ?>
				<form method="post" action="packages.php" onsubmit="return submitPackageGrid('analysis', 'analyses')">
				<input type="hidden" name="action" value="removeobject">
				<?=CSRFTokenField()?>
				<input type="hidden" name="objecttype" value="analysis">
				<input type="hidden" name="packageid" value="<?=$packageid?>">
				<input type="hidden" id="analysisSelected" name="objectidstodelete">
				<div id="analysisGrid"></div>
				<br>
				<button type="submit" class="ui orange button"><i class="trash icon"></i>Remove selected analyses</button>
				</form>
				<script type="text/javascript">
					$(document).ready(function () {
						createPackageGrid("analysis", "analysis", "analyses", [
							{ headerName: "UID", field: "uid", width: 130 },
							{ headerName: "Study", field: "studynum", width: 90, comparator: packageNaturalCompare },
							{ headerName: "Pipeline", field: "pipeline", flex: 1, minWidth: 250, tooltipField: "pipeline" },
							{ headerName: "Date", field: "date", width: 170 },
							{ headerName: "Status", field: "status", width: 130 }
						], <?=json_encode($analysisRowData, $jsonflags)?>);
					});
				</script>
				<? } else { ?>
				No analysis objects in this package
				<? } ?>
			</div>

			<!-- experiments tab -->
			<div class="ui bottom attached tab raised segment" data-tab="experiments">

				<div class="ui message">
					<div class="content">
						<div class="header">
							Object summary
						</div>
						<?=$numexperiments?> experiments
					</div>
				</div>

				<? if (count($experimentRowData) > 0) { ?>
				<form method="post" action="packages.php" onsubmit="return submitPackageGrid('experiments', 'experiments')">
				<input type="hidden" name="action" value="removeobject">
				<?=CSRFTokenField()?>
				<input type="hidden" name="objecttype" value="experiment">
				<input type="hidden" name="packageid" value="<?=$packageid?>">
				<input type="hidden" id="experimentsSelected" name="objectidstodelete">
				<div id="experimentsGrid"></div>
				<br>
				<button type="submit" class="ui orange button"><i class="trash icon"></i>Remove selected experiments</button>
				</form>
				<script type="text/javascript">
					$(document).ready(function () {
						createPackageGrid("experiments", "experiment", "experiments", [
							{ headerName: "Name", field: "name", width: 220, tooltipField: "name" },
							{ headerName: "Version", field: "version", width: 100 },
							{ headerName: "Description", field: "desc", flex: 1, minWidth: 250, tooltipField: "desc" },
							{ headerName: "Create date", field: "createdate", width: 170 },
							{ headerName: "Creator", field: "creator", width: 140 }
						], <?=json_encode($experimentRowData, $jsonflags)?>);
					});
				</script>
				<? } else { ?>
				No experiment objects in this package
				<? } ?>
			</div>

			<!-- ********** pipelines tab ********* -->
			<div class="ui bottom attached tab raised segment" data-tab="pipelines">

				<div class="ui message">
					<div class="content">
						<div class="header">
							Object summary
						</div>
						<?=$numpipelines?> pipelines
					</div>
				</div>

				<? if (count($pipelineRowData) > 0) { ?>
				<form method="post" action="packages.php" onsubmit="return submitPackageGrid('pipelines', 'pipelines')">
				<input type="hidden" name="action" value="removeobject">
				<?=CSRFTokenField()?>
				<input type="hidden" name="objecttype" value="pipeline">
				<input type="hidden" name="packageid" value="<?=$packageid?>">
				<input type="hidden" id="pipelinesSelected" name="objectidstodelete">
				<div id="pipelinesGrid"></div>
				<br>
				<button type="submit" class="ui orange button"><i class="trash icon"></i>Remove selected pipelines</button>
				</form>
				<script type="text/javascript">
					$(document).ready(function () {
						createPackageGrid("pipelines", "pipeline", "pipelines", [
							{ headerName: "Name", field: "name", width: 220, tooltipField: "name" },
							{ headerName: "Version", field: "version", width: 100 },
							{ headerName: "Description", field: "desc", flex: 1, minWidth: 250, tooltipField: "desc" },
							{ headerName: "Create date", field: "createdate", width: 170 }
						], <?=json_encode($pipelineRowData, $jsonflags)?>);
					});
				</script>
				<? } else { ?>
				No pipeline objects in this package
				<? } ?>
			</div>

			<div class="ui bottom attached tab raised segment" data-tab="datadict">
			</div>
		</div>
			
		<?
	}
	
	
	/* -------------------------------------------- */
	/* ------- DisplayPackageForm ----------------- */
	/* -------------------------------------------- */
	function DisplayPackageForm($packageid, $type) {
	
		/* populate the fields if this is an edit */
		if ($type == "edit") {
			if (!ValidID($packageid,'Package ID'))
				return;
			
			$sqlstring = "select * from packages where package_id = ?";
			$result = PkgQuery($sqlstring, array((int)$packageid), __LINE__);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			$createdate = date('M j, Y h:ia',strtotime($row['package_date']));
			$name = $row['package_name'];
			$desc = $row['package_desc'];
			$subjectDirFormat = $row['package_subjectdirformat'];
			$studyDirFormat = $row['package_studydirformat'];
			$seriesDirFormat = $row['package_seriesdirformat'];
			$dataFormat = $row['package_dataformat'];
			$license = $row['package_license'];
			$readme = $row['package_readme'];
			$changes = $row['package_changes'];
			$notes = $row['package_notes'];
		
			$formaction = "updatepackage";
			$formtitle = "$name";
			$submitbuttonlabel = "Update";
		}
		else {
			$formaction = "addpackage";
			$formtitle = "New Package";
			$submitbuttonlabel = "Add";
		}
		
	?>
		<div class="ui container">
			<div class="ui attached raised tertiary segment">
				<h2 class="header" style="color: #000"><?=htmlspecialchars($formtitle ?? '')?></h2>
			</div>
			<form method="post" action="packages.php" class="ui form attached fluid raised segment">
			<input type="hidden" name="action" value="<?=$formaction?>">
			<?=CSRFTokenField()?>
			<input type="hidden" name="packageid" value="<?=$packageid?>">

			<div class="field">
				<label>Name</label>
				<div class="field">
					<input type="text" name="packagename" value="<?=htmlspecialchars($name ?? '')?>" maxlength="255" required>
				</div>
			</div>

			<div class="field">
				<label>Description</label>
				<div class="field">
					<textarea name="packagedesc" rows="4"><?=htmlspecialchars($desc ?? '')?></textarea>
				</div>
			</div>
			<div class="ui grid">
				<div class="six wide column">
					<div class="field">
						<label>Package data format</label>
						<div class="ui selection dropdown">
							<input type="hidden" name="packageformat" value="<?=htmlspecialchars($dataFormat ?? 'orig')?>">
							<i class="dropdown icon"></i>
							<div class="default text">Package Data Format</div>
							<div class="scrollhint menu">
								<div class="item" data-value="orig"><b>Original</b> - <span style="font-size: smaller; color: #888">Leave data in original format</span></div>
								<div class="item" data-value="anon"><b>Anonymized</b> - <span style="font-size: smaller; color: #888">Remove PHI containing tags (DICOM only)</span></div>
								<div class="item" data-value="anonfull"><b>Full anonymization</b> - <span style="font-size: smaller; color: #888">Remove all tags, including dates and IDs (DICOM only)</span></div>
								<div class="item" data-value="nifti3d"><b>Nifti 3D</b> - <span style="font-size: smaller; color: #888">Convert any DICOM files to Nifti 3D format (.nii)</span></div>
								<div class="item" data-value="nifti3dgz"><b>Nifti 3D .gz</b> - <span style="font-size: smaller; color: #888">Convert any DICOM files to Nifti 3D gzip format (.nii.gz)</span></div>
								<div class="item" data-value="nifti4d"><b>Nifti 4D</b> - <span style="font-size: smaller; color: #888">Convert any DICOM files to Nifti 4D format (.nii)</span></div>
								<div class="item" data-value="nifti4dgz"><b>Nifti 4D .gz</b> - <span style="font-size: smaller; color: #888">Convert any DICOM files to Nifti 4D gzip format (.nii.gz)</span></div>
							</div>
						</div>
					</div>
				</div>
				<div class="three wide column">
					<div class="field">
						<label>Subject directory format</label>
						<div class="ui selection dropdown">
							<input type="hidden" name="subjectdirformat" value="<?=htmlspecialchars($subjectDirFormat ?? 'orig')?>">
							<i class="dropdown icon"></i>
							<div class="default text">Subject directory name</div>
							<div class="scrollhint menu">
								<div class="item" data-value="orig"><b>Original</b> - <span style="font-size: smaller; color: #888">Subject ID</span></div>
								<div class="item" data-value="seq"><b>Sequential</b> - <span style="font-size: smaller; color: #888">0001, 0002 ...</span></div>
							</div>
						</div>
					</div>
				</div>
				<div class="three wide column">
					<div class="field">
						<label>Study directory format</label>
						<div class="ui selection dropdown">
							<input type="hidden" name="studydirformat" value="<?=htmlspecialchars($studyDirFormat ?? 'orig')?>">
							<i class="dropdown icon"></i>
							<div class="default text">Study directory name</div>
							<div class="scrollhint menu">
								<div class="item" data-value="orig"><b>Original</b> - <span style="font-size: smaller; color: #888">Study num</span></div>
								<div class="item" data-value="seq"><b>Sequential</b> - <span style="font-size: smaller; color: #888">0001, 0002 ...</span></div>
							</div>
						</div>
					</div>
				</div>
				<div class="four wide column">
					<div class="field">
						<label>Series directory format</label>
						<div class="ui selection dropdown">
							<input type="hidden" name="seriesdirformat" value="<?=htmlspecialchars($seriesDirFormat ?? 'orig')?>">
							<i class="dropdown icon"></i>
							<div class="default text">Series directory name</div>
							<div class="scrollhint menu">
								<div class="item" data-value="orig"><b>Original</b> - <span style="font-size: smaller; color: #888">Series num</span></div>
								<div class="item" data-value="seq"><b>Sequential</b> - <span style="font-size: smaller; color: #888">0001, 0002 ...</span></div>
							</div>
						</div>
					</div>
				</div>
			</div>
			
			<script>
				$(document).ready(function() {
					$('.menu .item').tab();
					$('.tabular.menu .item').tab();
				});
			</script>
			
			<div class="ui top attached tabular menu">
				<a class="active item" data-tab="readme">Readme</a>
				<a class="item" data-tab="notes">Notes</a>
				<a class="item" data-tab="license">License</a>
				<a class="item" data-tab="changes">Changes</a>
			</div>
			<div class="ui bottom attached active tab segment" data-tab="readme">
				<textarea name="readme"><?=htmlspecialchars($readme ?? '')?></textarea>
			</div>
			<div class="ui bottom attached tab segment" data-tab="notes">
				<textarea name="notes"><?=htmlspecialchars($notes ?? '')?></textarea>
			</div>
			<div class="ui bottom attached tab segment" data-tab="license">
				<textarea name="license"><?=htmlspecialchars($license ?? '')?></textarea>
			</div>
			<div class="ui bottom attached tab segment" data-tab="changes">
				<textarea name="changes"><?=htmlspecialchars($changes ?? '')?></textarea>
			</div>
			
			<div class="ui two column grid">
				<div class="column">
					<? if ($type == "edit") { ?>
					<!-- submits the deletepackageform below, which sits outside this form because
					     forms cannot be nested -->
					<button type="submit" form="deletepackageform" class="ui red button"><i class="trash icon"></i>Delete</button>
					<? } ?>
				</div>
				<div class="column" align="right">
					<? if ($type == "edit") { ?>
					<a class="ui button" href="packages.php?action=displaypackage&packageid=<?=(int)$packageid?>">Cancel</a>
					<? } else { ?>
					<a class="ui button" href="packages.php">Cancel</a>
					<? } ?>
					<input type="submit" class="ui primary button" value="<?=$submitbuttonlabel?>">
				</div>
			</div>
		</form>
		<? if ($type == "edit") { ?>
		<!-- target of the Delete button inside the form above -->
		<form method="post" action="packages.php" id="deletepackageform" onsubmit="return confirm('Permanently delete this package? The imaging data itself is not deleted, only the package that references it, and its exported .sqrl files.')">
			<input type="hidden" name="action" value="deletepackage">
			<input type="hidden" name="packageid" value="<?=$packageid?>">
			<?=CSRFTokenField()?>
		</form>
		<? } ?>
		<br><br><br><br>
		<br><br><br><br>
		<br><br><br><br>
	<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayPackageList ----------------- */
	/* -------------------------------------------- */
	function DisplayPackageList() {
		ShowFlashMessage(); /* show any message from a mutating action that redirected here (PRG) */

		?>
		<div class="ui container">
		
			<div class="ui two column grid">
				<div class="column">
					<h2 class="ui header">
						<img src="images/squirrel-icon-64.png"></img>
						<div class="content">
							Packages
							<div class="sub header">Squirrel packages</div>
						</div>
					</h2>
				</div>
				<div class="right aligned column">
					<a class="ui primary large button" href="packages.php?action=addform"><i class="plus icon"></i> Create package</a>
				</div>
			</div>
			
			<table class="ui celled selectable grey compact table">
				<thead>
					<tr>
						<th>Name</th>
						<th>Description</th>
						<th>Create date</th>
						<th class="right aligned">Objects</th>
						<th>Last export date</th>
						<th class="right aligned">Export</th>
					</tr>
				</thead>
				<tbody>
					<?
						if (IsAdminUser()) {
							$sqlstring = "select * from packages order by package_name";
							$params = array();
						}
						else {
							$sqlstring = "select * from packages where user_id = ? order by package_name";
							$params = array((int)$_SESSION['userid']);
						}
						
						/* pre-fetch the most recent export submit date for every package in ONE grouped
						   query, keyed by package_id, instead of a per-row query inside the loop */
						$lastexports = array();
						$sqlstringE = "select b.package_id, max(a.submitdate) 'lastexport' from exports a inner join exportseries b on a.export_id = b.export_id group by b.package_id";
						$resultE = MySQLiQuery($sqlstringE, __FILE__, __LINE__);
						while ($rowE = mysqli_fetch_array($resultE, MYSQLI_ASSOC)) {
							$lastexports[$rowE['package_id']] = $rowE['lastexport'];
						}

						$result = PkgQuery($sqlstring, $params, __LINE__);
						while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
							$packageid = (int)$row['package_id'];
							$name = $row['package_name'];
							$desc = $row['package_desc'];
							$createdate = date('M j, Y h:ia',strtotime($row['package_date']));
						
							/* total objects held by this package, across every package_* table.
							   One query per package instead of one per table */
							$objecttables = array("package_analyses", "package_enrollments", "package_experiments", "package_interventions", "package_observations", "package_pipelines", "package_series", "package_studies", "package_subjects");
							$subselects = array();
							$paramsA = array();
							foreach ($objecttables as $objecttable) {
								$subselects[] = "(select count(*) from $objecttable where package_id = ?)";
								$paramsA[] = $packageid;
							}
							$sqlstringA = "select " . implode(" + ", $subselects) . " 'count'";
							$resultA = PkgQuery($sqlstringA, $paramsA, __LINE__);
							$rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC);
							$numobjects = $rowA['count'];

							/* most recent export submit date for this package (from the grouped pre-fetch
							   above); blank if it has never been exported */
							$lastexport = $lastexports[$packageid] ?? '';
							if (($lastexport != '') && ($lastexport != '0000-00-00 00:00:00'))
								$lastexportstr = date('M j, Y h:ia', strtotime($lastexport));
							else
								$lastexportstr = "<span class='ui grey text'>Never</span>";
							?>
							<tr>
								<td valign="top">
									<a href="packages.php?action=displaypackage&packageid=<?=$packageid?>"><b><?=htmlspecialchars($name ?? '')?></b></a>
								</td>
								<td valign="top"><?=htmlspecialchars($desc ?? '')?></td>
								<td valign="top"><?=htmlspecialchars($createdate ?? '')?></td>
								<td valign="top" class="right aligned"><tt><?=number_format($numobjects)?></tt></td>
								<td valign="top"><?=$lastexportstr?></td>
								<td valign="top" class="right aligned">
									<form method="post" action="packages.php" style="display: inline">
										<input type="hidden" name="action" value="export">
										<input type="hidden" name="packageid" value="<?=$packageid?>">
										<?=CSRFTokenField()?>
										<button type="submit" class="ui small green button"><i class="box open icon"></i> Export</button>
									</form>
								</td>
							</tr>
							<?
						}
					?>
				</tbody>
			</table>
		</div>
		<?
	}
	
	
	/* -------------------------------------------- */
	/* ------- ExportPackage ---------------------- */
	/* -------------------------------------------- */
	/* queues a squirrel export of the package. With a $publicdatasetid, the export is added as a download
	   to that public dataset instead of being kept for download from this page (admins only; see
	   doc/public-downloads.md) */
	function ExportPackage($packageid, $publicdatasetid = 0, $publicdownloadname = '', $publicdownloaddesc = '') {
		$ip = (string)getenv('REMOTE_ADDR');
		$username = (string)$_SESSION['username'];
		$ispublic = ((int)$publicdatasetid > 0) || (trim((string)$publicdownloadname) != '');

		/* the export list is shown from the package list too, so the package may not have been
		   opened (and pruned) recently. Prune first so the user knows what will not be exported */
		ShowPrunedObjects(PrunePackageMissingObjects($packageid));

		/* public dataset: the pending public_downloads row is filled in by the export module
		   (moduleExport::ExportPublicDownload) */
		$publicdownloadid = 0;
		if ($ispublic) {
			$publicdownloadid = CreatePublicDownloadForExport($publicdatasetid, $publicdownloadname, $publicdownloaddesc);
			if ($publicdownloadid < 1) {
				Error("Nothing was submitted.");
				return;
			}
			$sqlstring = "insert into exports (username, ip, download_flags, destinationtype, filetype, publicdownloadid, submitdate, status) values (?, ?, 'DOWNLOAD_PACKAGE', 'publicdownload', 'package', ?, now(), 'submitted')";
			PkgQuery($sqlstring, array($username, $ip, $publicdownloadid), __LINE__, $affected, $exportRowID);
		}
		else {
			$sqlstring = "insert into exports (username, ip, download_flags, destinationtype, filetype, submitdate, status) values (?, ?, 'DOWNLOAD_PACKAGE', 'web', 'package', now(), 'submitted')";
			PkgQuery($sqlstring, array($username, $ip), __LINE__, $affected, $exportRowID);
		}

		/* without an export row, the exportseries row below would point at export_id 0 and the
		   export module would never pick it up */
		if ((int)$exportRowID < 1) {
			if ($ispublic) LinkPublicDownloadExport($publicdownloadid, 0);
			Error("Unable to queue the package for export. Nothing was submitted.");
			return;
		}

		$sqlstring = "insert into exportseries (export_id, package_id, status) values (?, ?, 'submitted')";
		PkgQuery($sqlstring, array((int)$exportRowID, (int)$packageid), __LINE__, $affected);

		/* an export row with no exportseries row would show as queued but never run, so remove it */
		if ((int)$affected < 1) {
			PkgQuery("delete from exports where export_id = ?", array((int)$exportRowID), __LINE__);
			if ($ispublic) LinkPublicDownloadExport($publicdownloadid, 0);
			Error("Unable to queue the package for export. Nothing was submitted.");
			return;
		}

		if ($ispublic) {
			LinkPublicDownloadExport($publicdownloadid, (int)$exportRowID);
			Notice("Package queued for export to the public dataset. The download appears on the <a href='admindownloads.php'>Public datasets</a> page, and becomes available to users when the export is complete.");
		}
		else {
			Notice("Package queued for export. Status can be checked, and package can be downloaded, from this page.");
		}
	}


	/* -------------------------------------------- */
	/* ------- SplitPackageByModality ------------- */
	/* -------------------------------------------- */
	function SplitPackageByModality($packageid) {
		$packageid = (int)$packageid;

		$sqlstring = "select * from packages where package_id = ?";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$userid = (int)$row['user_id'];
		$createdate = $row['package_date'];
		$origname = (string)$row['package_name'];
		$desc = (string)$row['package_desc'];
		$subjectDirFormat = (string)$row['package_subjectdirformat'];
		$studyDirFormat = (string)$row['package_studydirformat'];
		$seriesDirFormat = (string)$row['package_seriesdirformat'];
		$dataFormat = (string)$row['package_dataformat'];
		$license = (string)$row['package_license'];
		$readme = (string)$row['package_readme'];
		$changes = (string)$row['package_changes'];
		$notes = (string)$row['package_notes'];

		/* get list of modalities in this package. The modality becomes part of a table name below,
		   so accept only modalities that actually have a <modality>_series table */
		$msgs = array();
		$modalities = array();
		$movedenrollmentids = array(); /* enrollment_id => true, for enrollments whose series were moved */
		$sqlstring = "select distinct(modality) 'modality' from package_series where package_id = ?";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$modality = strtolower(trim($row['modality'] ?? ''));
			if (IsSeriesModality($modality))
				$modalities[] = $modality;
			else
				$msgs[] = "Skipped series with an unrecognized modality [" . htmlspecialchars($row['modality'] ?? '') . "]";
		}

		foreach ($modalities as $modality) {

			//StartSQLTransaction();
			/* create new package for each modality */
			$newPackageName = $origname . " - " . strtoupper($modality);
			$newPackageID = -1;
			
			$sqlstring = "select package_id from packages where user_id = ? and package_name = ?";
			$result = PkgQuery($sqlstring, array($userid, $newPackageName), __LINE__);
			if (mysqli_num_rows($result) > 0) {
				$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
				$newPackageID = $row['package_id'];
			}
			else {
				$sqlstring = "insert ignore into packages (user_id, package_date, package_name, package_desc, package_subjectdirformat, package_studydirformat, package_seriesdirformat, package_dataformat, package_license, package_readme, package_changes, package_notes) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
				$params = array($userid, $createdate, $newPackageName, $desc, $subjectDirFormat, $studyDirFormat, $seriesDirFormat, $dataFormat, $license, $readme, $changes, $notes);
				PkgQuery($sqlstring, $params, __LINE__, $affected, $newPackageID);
			}

			/* never move series to an invalid package - that would orphan them permanently.
			   insert ignore returns an insert_id of 0 if the row was not created */
			if ((int)$newPackageID < 1) {
				$msgs[] = "Could not create or find package <b>" . htmlspecialchars($newPackageName) . "</b>. The $modality series were left in the original package.";
				continue;
			}

			/* remember which enrollments own the series being moved. After every modality has been
			   moved, any of these with nothing left in the original package are removed from it */
			$sqlstring = "select distinct st.enrollment_id from package_series ps inner join " . $modality . "_series ms on ms." . $modality . "series_id = ps.series_id inner join studies st on st.study_id = ms.study_id where ps.package_id = ? and ps.modality = ?";
			$result = PkgQuery($sqlstring, array($packageid, $modality), __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$movedenrollmentids[(int)$row['enrollment_id']] = true;
			}

			/* carry over the enrollments that own the series being moved, so the new package
			   still knows its subjects and their package-specific alternate IDs */
			$sqlstring = "insert ignore into package_enrollments (package_id, enrollment_id, package_subjectid) select ?, pe.enrollment_id, pe.package_subjectid from package_enrollments pe where pe.package_id = ? and pe.enrollment_id in (select st.enrollment_id from package_series ps inner join " . $modality . "_series ms on ms." . $modality . "series_id = ps.series_id inner join studies st on st.study_id = ms.study_id where ps.package_id = ? and ps.modality = ?)";
			PkgQuery($sqlstring, array((int)$newPackageID, $packageid, $packageid, $modality), __LINE__, $numenrollmentscopied);

			/* analyses belong to a study, so they go with the study's series. Find the studies of
			   the series being moved before the series themselves move */
			$movedstudyids = array();
			$sqlstring = "select distinct ms.study_id from package_series ps inner join " . $modality . "_series ms on ms." . $modality . "series_id = ps.series_id where ps.package_id = ? and ps.modality = ?";
			$result = PkgQuery($sqlstring, array($packageid, $modality), __LINE__);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$movedstudyids[] = (int)$row['study_id'];
			}
			$movedstudyids = CleanIDs($movedstudyids);

			/* move the analyses of those studies. As with series below, UPDATE IGNORE skips analyses
			   the target already holds, and the delete then removes them from the source */
			$numanalysesmoved = 0;
			$numanalysesduplicate = 0;
			if (count($movedstudyids) > 0) {
				$in = InPlaceholders($movedstudyids);
				$sqlstring = "update ignore package_analyses pa inner join analysis a on pa.analysis_id = a.analysis_id set pa.package_id = ? where pa.package_id = ? and a.study_id in ($in)";
				PkgQuery($sqlstring, array_merge(array((int)$newPackageID, $packageid), $movedstudyids), __LINE__, $numanalysesmoved);

				$sqlstring = "delete pa from package_analyses pa inner join analysis a on pa.analysis_id = a.analysis_id where pa.package_id = ? and a.study_id in ($in)";
				PkgQuery($sqlstring, array_merge(array($packageid), $movedstudyids), __LINE__, $numanalysesduplicate);
			}

			/* move the series for this modality into the new package. The target may already exist
			   from an earlier split and hold some of the same series, which would violate the
			   unique key (package_id, modality, series_id) and abort a plain UPDATE part-way. So
			   UPDATE IGNORE skips those rows, and they are then deleted from the source: the target
			   already has them, so the move is complete either way */
			$sqlstring = "update ignore package_series set package_id = ? where package_id = ? and modality = ?";
			PkgQuery($sqlstring, array((int)$newPackageID, $packageid, $modality), __LINE__, $numseriesmoved);

			$sqlstring = "delete from package_series where package_id = ? and modality = ?";
			PkgQuery($sqlstring, array($packageid, $modality), __LINE__, $numseriesduplicate);

			$msg = "<b>" . htmlspecialchars($newPackageName) . "</b> - moved $numseriesmoved series and $numanalysesmoved analyses, copied $numenrollmentscopied enrollments";
			if ($numseriesduplicate > 0)
				$msg .= " ($numseriesduplicate series were already in this package, and were removed from the original)";
			if ($numanalysesduplicate > 0)
				$msg .= " ($numanalysesduplicate analyses were already in this package, and were removed from the original)";
			$msgs[] = $msg;

			//CommitSQLTransaction();
		}

		/* the enrollments were copied, not moved, so the original still lists subjects whose series
		   all went to the new packages. Remove the ones with nothing left in the original (no
		   series, observations, interventions, or analyses). Subjects that weren't part of the
		   move are left alone, even if they hold no data, since they exist nowhere else */
		if (count($movedenrollmentids) > 0) {
			$emptyobjectids = array();
			foreach (GetPackageSubjects($packageid) as $enrollmentid => $subj) {
				if ((isset($movedenrollmentids[$enrollmentid])) && ($subj['series'] + $subj['observations'] + $subj['interventions'] + $subj['analyses'] == 0))
					$emptyobjectids[] = (int)$subj['objectid'];
			}
			if (count($emptyobjectids) > 0) {
				$sqlstring = "delete from package_enrollments where package_id = ? and packageenrollment_id in (" . InPlaceholders($emptyobjectids) . ")";
				PkgQuery($sqlstring, array_merge(array($packageid), $emptyobjectids), __LINE__, $numenrollmentsremoved);
				$msgs[] = "<b>" . htmlspecialchars($origname) . "</b> - removed $numenrollmentsremoved subjects that have no data left in this package";
			}
		}

		if (count($modalities) < 1)
			Notice("This package contains no series, so there was nothing to split.", "Nothing to split");
		else
			Notice(implode("<br>", $msgs), "Split " . htmlspecialchars($origname) . " into " . count($modalities) . " packages by modality");
	}


	/* -------------------------------------------- */
	/* ------- DeleteExportPath ------------------- */
	/* -------------------------------------------- */
	/* delete a file, symlink, or directory tree that sits directly inside [downloaddir], where package
	   exports are written. Refuses anything whose parent doesn't resolve to downloaddir itself.
	   Symlinks are unlinked, never followed, so a directory tree can't lead the delete outside
	   downloaddir. Returns true if the path no longer exists */
	function DeleteExportPath($path) {
		$dir = GetExportDir('web', 'package');
		$dir = ($dir == '') ? false : realpath($dir);
		if (($dir === false) || ($dir == '/') || (!is_dir($dir)))
			return false;
		if (realpath(dirname($path)) !== $dir)
			return false;

		if ((is_link($path)) || (is_file($path)))
			return @unlink($path);
		if (is_dir($path))
			return DeleteDirTree($path);

		return (!file_exists($path));
	}


	/* -------------------------------------------- */
	/* ------- DeleteDirTree ---------------------- */
	/* -------------------------------------------- */
	/* recursively delete a directory without following symlinks. Only called by DeleteExportPath() */
	function DeleteDirTree($dir) {
		$entries = @scandir($dir);
		if ($entries === false)
			return false;

		$ok = true;
		foreach ($entries as $entry) {
			if (($entry == ".") || ($entry == ".."))
				continue;
			$full = "$dir/$entry";
			if ((is_link($full)) || (!is_dir($full)))
				$ok = (@unlink($full) && $ok);
			else
				$ok = (DeleteDirTree($full) && $ok);
		}
		return (@rmdir($dir) && $ok);
	}


	/* -------------------------------------------- */
	/* ------- DeletePackage ---------------------- */
	/* -------------------------------------------- */
	/* deletes the package completely: its object pointers, the package row, and its exports
	   (exports/exportseries rows and the .sqrl files and directories on disk). Data in NiDB is
	   never touched */
	function DeletePackage($packageid) {
		if (!ValidID($packageid,'Package ID')) { return; }
		$packageid = (int)$packageid;

		$sqlstring = "select * from packages where package_id = ?";
		$result = PkgQuery($sqlstring, array($packageid), __LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$packageName = $row['package_name'] ?? '';
		$msgs = array();

		/* find this package's exports. Only package exports whose every exportseries row belongs to
		   this package are touched, so an export that also references something else is left alone */
		$exportids = array();
		$activeexports = 0;
		$sqlstring = "select a.export_id, a.status, (select count(*) from exportseries c where c.export_id = a.export_id and (c.package_id is null or c.package_id <> ?)) 'numother' from exports a where a.filetype = 'package' and a.export_id in (select b.export_id from exportseries b where b.package_id = ?)";
		$result = PkgQuery($sqlstring, array($packageid, $packageid), __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			if ((int)$row['numother'] > 0)
				continue;
			if (in_array($row['status'], array('submitted', 'pending', 'processing')))
				$activeexports++;
			$exportids[] = (int)$row['export_id'];
		}

		/* the export module reads these rows while it works, so deleting them mid-export would break
		   it. Refuse, and leave everything in place */
		if ($activeexports > 0) {
			Error("Package <b>" . htmlspecialchars($packageName) . "</b> has $activeexports export(s) still queued or running. Wait for them to finish, then delete the package. Nothing was deleted.");
			return;
		}

		/* delete each export's files, then its rows. Paths are built from the export ID, never
		   from the stored exported_path */
		$numfiles = 0;
		$failedpaths = array();
		foreach ($exportids as $exportid) {
			$base = GetExportDir('web', 'package') . "/NiDB-Squirrel-$exportid";
			foreach (array("$base.sqrl", $base) as $path) {
				if ((!file_exists($path)) && (!is_link($path)))
					continue;
				if (DeleteExportPath($path))
					$numfiles++;
				else
					$failedpaths[] = htmlspecialchars($path);
			}
		}
		if (count($exportids) > 0) {
			$in = InPlaceholders($exportids);
			PkgQuery("delete from exportseries where export_id in ($in)", $exportids, __LINE__, $numexportseries);
			PkgQuery("delete from exports where export_id in ($in)", $exportids, __LINE__, $numexports);
			$msgs[] = "Deleted $numexports exports and $numfiles export files/directories";
		}
		if (count($failedpaths) > 0)
			$msgs[] = "<span class='ui red text'>Could not delete " . implode(", ", $failedpaths) . ". Remove them manually.</span>";

		/* delete the package's objects, then the package. The table names come from this list,
		   never from user input */
		$objecttables = array(
			"package_analyses"      => "analyses",
			"package_enrollments"   => "enrollments",
			"package_experiments"   => "experiments",
			"package_interventions" => "interventions",
			"package_observations"  => "observations",
			"package_pipelines"     => "pipelines",
			"package_series"        => "series",
			"package_studies"       => "studies",
			"package_subjects"      => "subjects",
			"packages"              => "package"
		);
		foreach ($objecttables as $objecttable => $label) {
			$sqlstring = "delete from $objecttable where package_id = ?";
			PkgQuery($sqlstring, array($packageid), __LINE__, $numdeleted);
			$msgs[] = "Deleted $numdeleted $label";
		}

		?>
		<div class="ui text container">
			<div class="ui message">
				<div class="header">
					Deleted package <?=htmlspecialchars($packageName)?>
				</div>
				<ul class="list">
					<?
					foreach ($msgs as $msg) {
						echo "<li>$msg";
					}
					?>
				</ul>
			</div>
		</div>
		<?
	}
	
?>


<? include("footer.php") ?>
