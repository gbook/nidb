<?
 // ------------------------------------------------------------------------------
 // NiDB analysis.php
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
	ob_start();
?>

<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB - Manage Pipelines</title>
	</head>

<body>
	<div id="wrapper">
<?
	$timestart = microtime(true);

	require "functions.php";
	require "pipeline_functions.php";
	require "includes_php.php";
	require "includes_html.php";
	require "menu.php";
	RequireUserPermission('PIPELINE', "pipelines"); /* user permission; admins bypass */

	//PrintVariable($_POST, "POST");
	//exit();
	//PrintVariable($_GET, "GET");
	
	/* ----- setup variables ----- */
	/* mutating actions require POST + CSRF token */
	$action = GetSafeAction(array("deleteanalyses", "cancelanalyses", "copyanalyses", "createlinks", "rerunresults", "runsupplement", "markbad", "markgood", "markcomplete", "marksuccessful", "markunsuccessful", "rechecksuccess", "disable", "enable", "disabledebug", "enabledebug", "setanalysisnotes"));
	$id = GetVariable("id");
	$pagenum = GetVariable("pagenum");
	$numperpage = GetVariable("numperpage");
	
	$analysisid = GetVariable("analysisid");
	/* positive integer analysis IDs only (non-arrays give an empty list) */
	$analysisids = GetVariable("analysisids");
	$analysisids = is_array($analysisids) ? array_values(array_unique(array_filter(array_map('intval', $analysisids), function($v) { return $v > 0; }))) : array();
	$destination = GetVariable("destination");
	$version = GetVariable("version");
	$completefiles = GetVariable("completefiles");
	$dependency = GetVariable("dependency");
	$deplevel = GetVariable("deplevel");
	$depdir = GetVariable("depdir");
	$deplinktype = GetVariable("deplinktype");
	$groupid = GetVariable("groupid");
	$dynamicgroupid = GetVariable("dynamicgroupid");
	$level = GetVariable("level");
	$ishidden = GetVariable("pipelineishidden");
	
	$analysisnotes = GetVariable("analysisnotes");
	$listtype = GetVariable("listtype");
	
	$searchuid = GetVariable("searchuid");
	$searchstatus = GetVariable("searchstatus");
	$searchsuccess = GetVariable("searchsuccess");
	$sortby = GetVariable("sortby");
	$sortorder = GetVariable("sortorder");

	/* the list options are written back into the page and URLs, so keep only known values. searchuid and
	   searchstatus are free text (bound in the SQL, escaped on output) */
	$sortcolumns = array('studynum', 'visit', 'pipelineversion', 'studydate', 'numseries', 'status', 'successful', 'message', 'size', 'hostname', 'setuptime', 'setupcompletedate', 'clustertime', 'clustercompletedate');
	if (!in_array($sortby, $sortcolumns, true)) { $sortby = ""; }
	if (!in_array($sortorder, array('asc', 'desc'), true)) { $sortorder = ""; }
	if (!in_array((string)$searchsuccess, array('1', '2'), true)) { $searchsuccess = ""; }
	$searchuid = (string)($searchuid ?? '');
	$searchstatus = (string)($searchstatus ?? '');
	$numperpage = (int)$numperpage;
	$pagenum = (int)$pagenum;
	
	$returnpage = GetVariable("returnpage");
	
	/* determine action */
	/* PRG: mutating actions do their work, stash user-facing output in the flash, then
	   redirect (302) back to the GET list view so a refresh/Back can't re-submit. The
	   list render (DisplayAnalysisList) calls ShowFlashMessage() to print the message. */
	$listurl = "analysis.php?action=viewanalyses&id=" . urlencode($id) . "&numperpage=" . urlencode($numperpage) . "&pagenum=" . urlencode($pagenum) . "&searchuid=" . urlencode($searchuid) . "&searchstatus=" . urlencode($searchstatus) . "&searchsuccess=" . urlencode($searchsuccess) . "&sortby=" . urlencode($sortby) . "&sortorder=" . urlencode($sortorder);
	/* Permissions (decision 2026-11-12): pipelines and analyses are readable by everyone. Changing
	   analyses needs the pipeline owner, an admin/siteadmin, or project admin of the study's project
	   (CheckAnalysisManagePerms); copying/linking only reads them, so anyone may. Pipeline-level
	   changes (enable/disable/debug) need the owner or an admin/siteadmin (CanManagePipeline) */
	$analysisactions = array("deleteanalyses", "cancelanalyses", "rerunresults", "runsupplement", "markbad", "markgood", "markcomplete", "marksuccessful", "markunsuccessful", "rechecksuccess");
	$pipelineactions = array("disable", "enable", "disabledebug", "enabledebug");
	$permerror = "";
	if (in_array($action, array_merge($analysisactions, array("copyanalyses", "createlinks")), true) && (count($analysisids) == 0)) {
		$permerror = "No analyses were selected";
	}
	elseif (in_array($action, $analysisactions, true) && !CheckAnalysisManagePerms($analysisids)) {
		$permerror = "You can only change analyses of pipelines you own, or as an admin or project admin. Nothing was changed";
	}
	elseif ((($action == "deleteanalyses") || ($action == "cancelanalyses")) && !AnalysesInPipeline($analysisids, $id)) {
		/* deleting also disables the pipeline in the request, so the analyses must belong to it */
		$permerror = "The selected analyses do not belong to this pipeline. Nothing was changed";
	}
	elseif (($action == "setanalysisnotes") && !CheckAnalysisManagePerms(array((int)$analysisid))) {
		$permerror = "You can only change notes on analyses of pipelines you own, or as an admin or project admin";
	}
	elseif (in_array($action, $pipelineactions, true) && !CanManagePipeline($id)) {
		$permerror = "Only the pipeline owner or an admin can change this pipeline";
	}
	if ($permerror != "") {
		ob_start();
		Error($permerror);
		$_SESSION['flash'] = ob_get_clean();
		RedirectTo($listurl);
	}

	switch ($action) {
		case 'viewjob': DisplayJob($id); break;
		case 'viewlists': DisplayPipelineLists($id, $listtype); break;
		case 'viewanalyses': DisplayAnalysisList($id, $numperpage, $pagenum, $searchuid, $searchstatus, $searchsuccess, $sortby, $sortorder); break;
		case 'exportanalysiscsv': ExportAnalysisCSV($id, $searchuid, $searchstatus, $searchsuccess, $sortby, $sortorder); break;
		case 'viewfailedanalyses': DisplayFailedAnalysisList($id, $numperpage, $pagenum); break;
		case 'deleteanalyses':
			ob_start();
			DeleteAnalyses($id, $analysisids);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'cancelanalyses':
			ob_start();
			CancelAnalyses($id, $analysisids);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'copyanalyses':
			ob_start();
			CopyAnalyses($analysisids, $destination);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'createlinks':
			ob_start();
			CreateLinks($analysisids, $destination);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'rerunresults':
			ob_start();
			RerunResults($analysisids);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'runsupplement':
			ob_start();
			RunSupplement($analysisids);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'markbad':
			ob_start();
			MarkAnalysis($analysisids, 'bad');
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'markgood':
			ob_start();
			MarkAnalysis($analysisids, 'good');
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'markcomplete':
			ob_start();
			MarkComplete($analysisids);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'marksuccessful':
			ob_start();
			MarkSuccessful($analysisids);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'markunsuccessful':
			ob_start();
			MarkUnsuccessful($analysisids);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'rechecksuccess':
			ob_start();
			RecheckSuccess($analysisids);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'disable':
			ob_start();
			DisablePipeline($id);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'enable':
			ob_start();
			EnablePipeline($id);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		/* the shared pipeline status header (pipeline_functions.php) posts these here */
		case 'disabledebug':
			ob_start();
			DisablePipelineDebug($id);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'enabledebug':
			ob_start();
			EnablePipelineDebug($id);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
		case 'viewlogs': DisplayLogs($id, $analysisid); break;
		case 'setanalysisnotes':
			ob_start();
			SetAnalysisNotes($analysisid, $analysisnotes);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo($listurl);
			break;
	}
	
	
	/* ------------------------------------ functions ------------------------------------ */

	/* -------------------------------------------- */
	/* ------- AnalysesInPipeline ----------------- */
	/* -------------------------------------------- */
	/* true if every analysis ID in $ids belongs to pipeline $pipelineid */
	function AnalysesInPipeline($ids, $pipelineid) {
		$pipelineid = (int)$pipelineid;
		if (!is_array($ids) || (count($ids) == 0) || ($pipelineid < 1))
			return false;

		$placeholders = implode(',', array_fill(0, count($ids), '?'));
		$sqlstring = "select count(*) 'n' from analysis where pipeline_id = ? and analysis_id in ($placeholders)";
		$params = array_merge(array($pipelineid), $ids);
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, str_repeat('i', count($params)), ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		return ((int)$row['n'] == count($ids));
	}


	/* -------------------------------------------- */
	/* ------- SetAnalysisNotes ------------------- */
	/* -------------------------------------------- */
	function SetAnalysisNotes($id, $notes) {
		/* check input parameters */
		if (!ValidID($id,'Pipeline ID')) { return; }
		
		$stmt = mysqli_prepare($GLOBALS['linki'], "update analysis set analysis_notes = ? where analysis_id = ?");
		mysqli_stmt_bind_param($stmt, 'si', $notes, $id);
		$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
		mysqli_stmt_close($stmt);
		//PrintSQL($sqlstring);
		
		?><div align="center"><span class="message">Analysis [<?=(int)$id?>] notes updated</span></div><?
	}
	

	/* -------------------------------------------- */
	/* ------- GetAnalysisListSQL ----------------- */
	/* -------------------------------------------- */
	function GetAnalysisListSQL($id, $searchuid, $searchstatus, $searchsuccess, $sortby, $sortorder, $limitstart = "", $limitcount = "", &$types = '', &$params = array()) {

		if (!ValidID($id,'Pipeline ID')) { return false; }
		/* build the bound parameters alongside the SQL (identifiers/keywords can't be bound) */
		$types = '';
		$params = array();
		/* whitelist the sort direction - it goes into "order by" and can't be a bound param.
		   Only explicit 'desc' descends; anything else (incl. blank) keeps the original ASC default. */
		$dir = (strtolower($sortorder) === 'desc') ? 'desc' : 'asc';

		$base = "select *, timediff(analysis_enddate, analysis_startdate) 'analysis_time', timediff(analysis_clusterenddate, analysis_clusterstartdate) 'cluster_time' from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.pipeline_id = ?";
		$types .= 'i'; $params[] = $id;

		if (($searchuid == "") && ($searchstatus == "") && ($searchsuccess == "")) {
			$sqlstring = $base . " and a.analysis_status not in ('NoMatchingSeries','NoMatchingStudies','NoMatchingStudyDependency','IncompleteDependency','BadDependency')";
		}
		else {
			$sqlstring = $base;
			if ($searchuid != "") {
				$sqlstring .= " and d.uid like ?";
				$types .= 's'; $params[] = '%' . $searchuid . '%';
			}
			if ($searchstatus != "") {
				if ($searchstatus == "allothers") {
					$sqlstring .= " and a.analysis_status in ('','NoMatchingSeries','NoMatchingStudies','NoMatchingStudyDependency','IncompleteDependency','BadDependency')";
				}
				else {
					$sqlstring .= " and a.analysis_status = ?";
					$types .= 's'; $params[] = $searchstatus;
				}
			}
			if ($searchsuccess == 1) {
				$sqlstring .= " and a.analysis_iscomplete = 1";
			}
			if ($searchsuccess == 2) {
				$sqlstring .= " and a.analysis_iscomplete = 0 and a.analysis_status = 'complete'";
			}
		}

		switch ($sortby) {
			case 'studynum':
				$sqlstring .= " order by uid $dir, study_num $dir";
				break;
			case 'visit':
				$sqlstring .= " order by study_type $dir";
				break;
			case 'pipelineversion':
				$sqlstring .= " order by pipeline_version $dir";
				break;
			case 'studydate':
				$sqlstring .= " order by study_datetime $dir";
				break;
			case 'numseries':
				$sqlstring .= " order by analysis_numseries $dir";
				break;
			case 'status':
				$sqlstring .= " order by analysis_status $dir";
				break;
			case 'successful':
				$sqlstring .= " order by analysis_iscomplete $dir";
				break;
			case 'message':
				$sqlstring .= " order by analysis_statusmessage $dir";
				break;
			case 'size':
				$sqlstring .= " order by analysis_disksize $dir";
				break;
			case 'hostname':
				$sqlstring .= " order by analysis_hostname $dir";
				break;
			case 'setuptime':
				$sqlstring .= " order by analysis_time $dir";
				break;
			case 'setupcompletedate':
				$sqlstring .= " order by analysis_enddate $dir";
				break;
			case 'clustertime':
				$sqlstring .= " order by cluster_time $dir";
				break;
			case 'clustercompletedate':
				$sqlstring .= " order by analysis_clusterenddate $dir";
				break;
			default:
				/* error analyses first, then the original status/date ordering */
				$sqlstring .= " order by (a.analysis_status = 'error') desc, a.analysis_status desc, study_datetime desc";
		}

		if (($limitstart !== "") && ($limitcount !== "")) {
			$sqlstring .= " limit ?, ?";
			$types .= 'ii'; $params[] = (int)$limitstart; $params[] = (int)$limitcount;
		}

		return $sqlstring;
	}


	/* -------------------------------------------- */
	/* ------- ExportAnalysisCSV ------------------ */
	/* -------------------------------------------- */
	function ExportAnalysisCSV($id, $searchuid, $searchstatus, $searchsuccess, $sortby, $sortorder) {

		if (!ValidID($id,'Pipeline ID')) { return; }

		$stmt = mysqli_prepare($GLOBALS['linki'], "select * from pipelines where pipeline_id = ?");
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
		mysqli_stmt_close($stmt);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$pipeline_name = preg_replace("/[^A-Za-z0-9._-]+/", "_", $row['pipeline_name']);
		$pipeline_level = $row['pipeline_level'];
		if ($pipeline_name == "") {
			$pipeline_name = "analysis";
		}

		$types = ''; $params = array();
		$sqlstring = GetAnalysisListSQL($id, $searchuid, $searchstatus, $searchsuccess, $sortby, $sortorder, "", "", $types, $params);
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, $types, ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);

		while (ob_get_level() > 0) {
			ob_end_clean();
		}

		header("Content-Type: text/csv; charset=utf-8");
		header("Content-Disposition: attachment; filename=\"analysis-" . $pipeline_name . "-" . date("Ymd-His") . ".csv\"");

		$output = fopen("php://output", "w");

		$header = array();
		$header[] = "Analysis ID";
		$header[] = "Study UID";
		$header[] = "Study Number";
		$header[] = "Visit";
		$header[] = "Pipeline Version";
		if ($pipeline_level == 1) {
			$header[] = "Study Date";
			$header[] = "Number of Series";
		}
		$header[] = "Status";
		$header[] = "Successful";
		$header[] = "Notes";
		$header[] = "Message";
		$header[] = "Message Date";
		$header[] = "Size (bytes)";
		$header[] = "Hostname";
		$header[] = "Setup Time";
		$header[] = "Setup Completed Date";
		$header[] = "Cluster Time";
		$header[] = "Cluster Completed Date";
		fputcsv($output, $header);

		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$csvrow = array();
			$csvrow[] = $row['analysis_id'];
			$csvrow[] = $row['uid'];
			$csvrow[] = $row['study_num'];
			$csvrow[] = $row['study_type'];
			$csvrow[] = $row['pipeline_version'];
			if ($pipeline_level == 1) {
				$csvrow[] = $row['study_datetime'];
				$csvrow[] = $row['analysis_numseries'];
			}
			$csvrow[] = $row['analysis_status'];
			$csvrow[] = $row['analysis_iscomplete'] ? "Yes" : "No";
			$csvrow[] = $row['analysis_notes'];
			$csvrow[] = $row['analysis_statusmessage'];
			$csvrow[] = $row['analysis_statusdatetime'];
			$csvrow[] = $row['analysis_disksize'];
			$csvrow[] = $row['analysis_hostname'];
			$csvrow[] = $row['analysis_time'];
			$csvrow[] = $row['analysis_enddate'];
			$csvrow[] = $row['cluster_time'];
			$csvrow[] = $row['analysis_clusterenddate'];
			fputcsv($output, $csvrow);
		}

		fclose($output);
		exit();
	}


	/* -------------------------------------------- */
	/* ------- DeleteAnalyses --------------------- */
	/* -------------------------------------------- */
	function DeleteAnalyses($id, $analysisids) {

		if (!ValidID($id,'Pipeline ID')) { return; }
	
		/*disable this pipeline */
		DisablePipeline($id);

		$sqlstring = "select max(group_id) 'maxgroupid' from fileio_requests";
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$groupid = $row['maxgroupid'] + 1;
		
		$msg = "";
		foreach ($analysisids as $analysisid) {
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "update analysis set analysis_statusmessage = 'Queued for deletion' where analysis_id = ?");
			mysqli_stmt_bind_param($stmt, 'i', $analysisid);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "select d.uid, b.study_num, e.pipeline_name, e.pipeline_level, e.pipeline_dirstructure from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id left join pipelines e on a.pipeline_id = e.pipeline_id where a.analysis_id = ?");
			mysqli_stmt_bind_param($stmt, 'i', $analysisid);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			$uid = $row['uid'];
			$studynum = $row['study_num'];
			$pipelinename = $row['pipeline_name'];
			$pipelinelevel = $row['pipeline_level'];
			$pipelinedirstructure = $row['pipeline_dirstructure'];

			if (($pipelinelevel == 0) || ($pipelinelevel == 1)) {
				$analysislevel = 'analysis';
			}
			elseif ($pipelinelevel == 2) {
				$analysislevel = 'groupanalysis';
			}
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "insert into fileio_requests (fileio_operation, group_id, data_type, data_id, username, requestdate) values ('delete', ?, ?, ?, ?, now())");
			mysqli_stmt_bind_param($stmt, 'isis', $groupid, $analysislevel, $analysisid, $GLOBALS['username']);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			if ($pipelinelevel == 1) {
				if ($pipelinedirstructure == "b") {
					$datapath = $GLOBALS['cfg']['analysisdirb'] . "/$pipelinename/$uid/$studynum";
				}
				else {
					$datapath = $GLOBALS['cfg']['analysisdir'] . "/$uid/$studynum/$pipelinename";
				}
			}
			elseif ($pipelinelevel == 2) {
				$datapath = $GLOBALS['cfg']['groupanalysisdir'] . "/$pipelinename";
			}
			$msg .= "<tt>$datapath</tt><br>";
		}
		Notice($msg, "Analyses queued for deletion");
	}


	/* -------------------------------------------- */
	/* ------- CancelAnalyses --------------------- */
	/* -------------------------------------------- */
	function CancelAnalyses($id, $analysisids) {

		if (!ValidID($id,'Pipeline ID')) { return; }
	
		/*disable this pipeline */
		DisablePipeline($id);

		$sqlstring = "select max(group_id) 'maxgroupid' from fileio_requests";
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$groupid = $row['maxgroupid'] + 1;
		
		$msg = "";
		foreach ($analysisids as $analysisid) {
			
			/* only running analyses can be cancelled; leave the message on finished ones alone (the fileio module reports why it didn't cancel them) */
			$stmt = mysqli_prepare($GLOBALS['linki'], "update analysis set analysis_statusmessage = 'Queued for cancellation' where analysis_id = ? and analysis_status in ('pending','submitted','started','processing')");
			mysqli_stmt_bind_param($stmt, 'i', $analysisid);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "select d.uid, b.study_num, e.pipeline_name, e.pipeline_level, e.pipeline_dirstructure from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id left join pipelines e on a.pipeline_id = e.pipeline_id where a.analysis_id = ?");
			mysqli_stmt_bind_param($stmt, 'i', $analysisid);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			$uid = $row['uid'];
			$studynum = $row['study_num'];
			$pipelinename = $row['pipeline_name'];
			$pipelinelevel = $row['pipeline_level'];
			$pipelinedirstructure = $row['pipeline_dirstructure'];

			if (($pipelinelevel == 0) || ($pipelinelevel == 1)) {
				$analysislevel = 'analysis';
			}
			elseif ($pipelinelevel == 2) {
				$analysislevel = 'groupanalysis';
			}
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "insert into fileio_requests (fileio_operation, group_id, data_type, data_id, username, requestdate) values ('cancel', ?, ?, ?, ?, now())");
			mysqli_stmt_bind_param($stmt, 'isis', $groupid, $analysislevel, $analysisid, $GLOBALS['username']);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			if ($pipelinelevel == 1) {
				if ($pipelinedirstructure == "b") {
					$datapath = $GLOBALS['cfg']['analysisdirb'] . "/$pipelinename/$uid/$studynum";
				}
				else {
					$datapath = $GLOBALS['cfg']['analysisdir'] . "/$uid/$studynum/$pipelinename";
				}
			}
			elseif ($pipelinelevel == 2) {
				$datapath = $GLOBALS['cfg']['groupanalysisdir'] . "/$pipelinename";
			}
			$msg .= "<tt>$datapath</tt><br>";
		}
		Notice($msg, "Analyses queued for cancellation");
	}


	/* -------------------------------------------- */
	/* ------- CopyAnalyses ----------------------- */
	/* -------------------------------------------- */
	function CopyAnalyses($analysisids, $destination) {

		$sqlstring = "select max(group_id) 'maxgroupid' from fileio_requests";
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$groupid = $row['maxgroupid'] + 1;
		
		foreach ($analysisids as $analysisid) {
		
			if (!ValidID($analysisid,'Analysis ID')) { return; }
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "insert into fileio_requests (fileio_operation, group_id, data_type, data_id, data_destination, username, requestdate) values ('copy', ?, 'analysis', ?, ?, ?, now())");
			mysqli_stmt_bind_param($stmt, 'iiss', $groupid, $analysisid, $destination, $GLOBALS['username']);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			?><span class="codelisting"><?=htmlspecialchars(GetAnalysisPath($analysisid) ?? '')?> queued for copy to <?=htmlspecialchars($destination ?? '')?></span><br><?
			
		}
	}

	
	/* -------------------------------------------- */
	/* ------- CreateLinks ------------------------ */
	/* -------------------------------------------- */
	function CreateLinks($analysisids, $destination) {

		$sqlstring = "select max(group_id) 'maxgroupid' from fileio_requests";
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$groupid = $row['maxgroupid'] + 1;
		
		foreach ($analysisids as $analysisid) {
		
			if (!ValidID($analysisid,'Analysis ID')) { return; }
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "insert into fileio_requests (fileio_operation, group_id, data_type, data_id, data_destination, username, requestdate) values ('createlinks', ?, 'analysis', ?, ?, ?, now())");
			mysqli_stmt_bind_param($stmt, 'iiss', $groupid, $analysisid, $destination, $GLOBALS['username']);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			?><span class="codelisting"><?=htmlspecialchars(GetAnalysisPath($analysisid) ?? '')?> queued for link creation in <?=htmlspecialchars($destination ?? '')?></span><br><?
			
		}
	}


	/* -------------------------------------------- */
	/* ------- RerunResults ----------------------- */
	/* -------------------------------------------- */
	function RerunResults($analysisids) {
	
		foreach ($analysisids as $analysisid) {
			
			if (!ValidID($analysisid,'Analysis ID')) { return; }
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "update analysis set analysis_statusmessage = 'Results queued for rerun', analysis_rerunresults = 1 where analysis_id = ?");
			mysqli_stmt_bind_param($stmt, 'i', $analysisid);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			?><span class="codelisting"><?=htmlspecialchars(GetAnalysisPath($analysisid) ?? '')?> results queued to be rerun</span><br><?
		}
	}

	
	/* -------------------------------------------- */
	/* ------- RunSupplement ---------------------- */
	/* -------------------------------------------- */
	function RunSupplement($analysisids) {
	
		foreach ($analysisids as $analysisid) {

			if (!ValidID($analysisid,'Analysis ID')) { return; }
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "update analysis set analysis_statusmessage = 'Queued for supplement run', analysis_runsupplement = 1 where analysis_id = ?");
			mysqli_stmt_bind_param($stmt, 'i', $analysisid);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			?><span class="codelisting"><?=htmlspecialchars(GetAnalysisPath($analysisid) ?? '')?> analysis queued for supplement run</span><br><?
		}
	}
	

	/* -------------------------------------------- */
	/* ------- MarkAnalysis ----------------------- */
	/* -------------------------------------------- */
	function MarkAnalysis($analysisids, $status) {
		
		foreach ($analysisids as $analysisid) {

			if (!ValidID($analysisid,'Analysis ID')) { return; }
			
			if ($status == 'bad') {
				$isbad = 1;
				$mark = "bad";
			}
			else {
				$isbad = 0;
				$mark = "good";
			}
			$stmt = mysqli_prepare($GLOBALS['linki'], "update analysis set analysis_isbad = ? where analysis_id = ?");
			mysqli_stmt_bind_param($stmt, 'ii', $isbad, $analysisid);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			?><span class="codelisting"><?=htmlspecialchars(GetAnalysisPath($analysisid) ?? '')?> marked as <?=$mark?></span><br><?
		}
	}

	
	/* -------------------------------------------- */
	/* ------- MarkComplete ----------------------- */
	/* -------------------------------------------- */
	function MarkComplete($analysisids) {
		
		foreach ($analysisids as $analysisid) {

			if (!ValidID($analysisid,'Analysis ID')) { return; }
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "update analysis set analysis_status = 'complete', analysis_statusmessage = 'Marked as complete', analysis_rerunresults = 0, analysis_runsupplement = 0 where analysis_id = ?");
			mysqli_stmt_bind_param($stmt, 'i', $analysisid);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			?><span class="codelisting"><?=htmlspecialchars(GetAnalysisPath($analysisid) ?? '')?> marked as complete</span><br><?
		}
	}


	/* -------------------------------------------- */
	/* ------- MarkSuccessful --------------------- */
	/* -------------------------------------------- */
	function MarkSuccessful($analysisids) {
		
		foreach ($analysisids as $analysisid) {

			if (!ValidID($analysisid,'Analysis ID')) { return; }
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "update analysis set analysis_iscomplete = 1 where analysis_id = ?");
			mysqli_stmt_bind_param($stmt, 'i', $analysisid);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			?><span class="codelisting"><?=htmlspecialchars(GetAnalysisPath($analysisid) ?? '')?> marked as successful</span><br><?
		}
	}


	/* -------------------------------------------- */
	/* ------- MarkUnsuccessful ------------------- */
	/* -------------------------------------------- */
	function MarkUnsuccessful($analysisids) {
		
		foreach ($analysisids as $analysisid) {

			if (!ValidID($analysisid,'Analysis ID')) { return; }
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "update analysis set analysis_iscomplete = 0 where analysis_id = ?");
			mysqli_stmt_bind_param($stmt, 'i', $analysisid);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			?><span class="codelisting"><?=htmlspecialchars(GetAnalysisPath($analysisid) ?? '')?> marked as unsuccessful</span><br><?
		}
	}
	
	
	/* -------------------------------------------- */
	/* ------- RecheckSuccess --------------------- */
	/* -------------------------------------------- */
	function RecheckSuccess($analysisids) {
		
		$sqlstring = "select max(group_id) 'maxgroupid' from fileio_requests";
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$groupid = $row['maxgroupid'] + 1;
		
		foreach ($analysisids as $analysisid) {
		
			if (!ValidID($analysisid,'Analysis ID')) { return; }
			
			$stmt = mysqli_prepare($GLOBALS['linki'], "insert into fileio_requests (fileio_operation, group_id, data_type, data_id, username, requestdate) values ('rechecksuccess', ?, 'analysis', ?, ?, now())");
			mysqli_stmt_bind_param($stmt, 'iis', $groupid, $analysisid, $GLOBALS['username']);
			$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
			mysqli_stmt_close($stmt);
			
			?><span class="codelisting"><?=htmlspecialchars(GetAnalysisPath($analysisid) ?? '')?> to be rechecked for successful file(s)</span><br><?
		}
	}

	
	/* -------------------------------------------- */
	/* ------- DisplayPipelineLists --------------- */
	/* -------------------------------------------- */
	function DisplayPipelineLists($id, $listtype) {
		/* check input parameters */
		if (!ValidID($id,'Pipeline ID')) { return; }
		
		# get pipeline name
		$stmt = mysqli_prepare($GLOBALS['linki'], "select pipeline_name from pipelines where pipeline_id = ?");
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
		mysqli_stmt_close($stmt);
		//PrintSQL($sqlstring);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$pipelinename = $row['pipeline_name'];

		switch ($listtype) {
			case 'failedanalyses':
				$sqlstring = "select uid, study_num, study_id, subject_id, study_datetime from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.pipeline_id = $id and a.analysis_status in ('NoMatchingSeries','NoMatchingStudies','NoMatchingStudyDependency','IncompleteDependency','BadDependency') order by a.analysis_status desc, study_datetime desc"; break;
			case 'successfulanalyses':
			default:
				?>Successful analyses<br><br><?
				$sqlstring = "select d.uid, b.study_num, b.study_id, d.subject_id, b.study_datetime, weekofyear(b.study_datetime) 'week', c.project_id from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.pipeline_id = $id and a.analysis_status not in ('NoMatchingSeries','NoMatchingStudies','NoMatchingStudyDependency','IncompleteDependency','BadDependency') order by a.analysis_status desc, study_datetime desc";
				break;
		}
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
		//PrintSQLTable($result);
		echo "<textarea>\n";
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$uid = $row['uid'];
			$studynum = $row['study_num'];
			$studyid = $row['study_id'];
			$subjectid = $row['subject_id'];
			$studydatetime = $row['study_datetime'];
			$week = $row['week'];
			$projectid = $row['project_id'];
			echo htmlspecialchars("mkdir -m 777 -p /home/".$GLOBALS['username']."/onrc/data/defaultmode/week$week; ln -s /home/pipeline/onrc/data/pipeline/$uid/$studynum/$pipelinename /home/".$GLOBALS['username']."/onrc/data/defaultmode/week$week/$uid$studynum") . "\n";
		}
		echo "</textarea>";
	}


	/* -------------------------------------------- */
	/* ------- DisplayAnalysisList ---------------- */
	/* -------------------------------------------- */
	function DisplayAnalysisList($id, $numperpage, $pagenum, $searchuid, $searchstatus, $searchsuccess, $sortby, $sortorder) {

		/* check input parameters */
		if (!ValidID($id,'Pipeline ID')) { return; }

		/* show the change controls to users who may change at least some of these analyses (owner,
		   admins, project admins); the handlers check each analysis */
		$canmanage = (CanManagePipeline($id) || IsAnyProjectAdmin());

		$stmt = mysqli_prepare($GLOBALS['linki'], "select * from pipelines where pipeline_id = ?");
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
		mysqli_stmt_close($stmt);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$pipeline_name = $row['pipeline_name'];
		$pipeline_desc = $row['pipeline_desc'];
		$pipeline_level = $row['pipeline_level'];
		$pipeline_version = $row['pipeline_version'];
		$pipeline_status = $row['pipeline_status'];
		$pipeline_statusmessage = $row['pipeline_statusmessage'];
		$pipeline_laststart = $row['pipeline_laststart'];
		$pipeline_lastfinish = $row['pipeline_lastfinish'];
		$pipeline_lastcheck = $row['pipeline_lastcheck'];
		$isenabled = $row['pipeline_enabled'];
		$isdebug = $row['pipeline_debug'];

		DisplayPipelineStatus($pipeline_name, $pipeline_desc, $isenabled, $isdebug, $id, "analysis", $pipeline_status, $pipeline_statusmessage, $pipeline_laststart, $pipeline_lastfinish, $pipeline_lastcheck);

		/* PRG: show any message stashed by a mutating action before it redirected here */
		ShowFlashMessage();

		/* no pagination - all analyses are listed and the page scrolls */
		$limitstart = "";
		$limitcount = "";

		if (($sortorder == "asc") || ($sortorder == "")) { $newsortorder = "desc"; }
		elseif ($sortorder == "desc") { $newsortorder = "asc"; }

		if ($sortorder == "asc") { $sortarrow = "<i class='arrow up icon'></i>"; } else { $sortarrow = "<i class='arrow down icon'></i>"; }
		
		/* create the color lookup table */
		$colors = GenerateColorGradient();
		
		/* run the sql query here to get the row count */
		$types = ''; $params = array();
		if (($searchuid == "") && ($searchstatus == "") && ($searchsuccess == "")) {
			$sqlstring = "select count(*) 'count' from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.pipeline_id = ? and analysis_status not in ('NoMatchingSeries','NoMatchingStudies','NoMatchingStudyDependency','IncompleteDependency','BadDependency')";
			$types .= 'i'; $params[] = $id;
		}
		else {
			$sqlstring = "select count(*) 'count' from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.pipeline_id = ?";
			$types .= 'i'; $params[] = $id;
			if ($searchuid != "") {
				$sqlstring .= " and d.uid like ?";
				$types .= 's'; $params[] = '%' . $searchuid . '%';
			}
			if ($searchstatus != "") {
				if ($searchstatus == "allothers") {
					$sqlstring .= " and analysis_status in ('','NoMatchingSeries','NoMatchingStudies','NoMatchingStudyDependency','IncompleteDependency','BadDependency')";
				}
				else {
					$sqlstring .= " and analysis_status = ?";
					$types .= 's'; $params[] = $searchstatus;
				}
			}
		}
		if ($searchsuccess == 1) {
			$sqlstring .= " and a.analysis_iscomplete = 1";
		}
		if ($searchsuccess == 2) {
			$sqlstring .= " and a.analysis_iscomplete = 0 and a.analysis_status = 'complete'";
		}
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, $types, ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$numrows = $row['count'];
		?>
		<div id="dialogbox" title="Dialog Box" style="display:none;">Loading...</div>
		<script type="text/javascript">
		$(function() {
			$("#studiesall").click(function() {
				var checked_status = this.checked;
				$(".allstudies").find("input[type='checkbox']").each(function() {
					this.checked = checked_status;
				});
			});
			$("#analysesall").click(function() {
				var checked_status = this.checked;
				$(".allanalyses").find("input[type='checkbox']").each(function() {
					this.checked = checked_status;
				});
			});

			/* checkbox cells: click anywhere in the cell to toggle, click-drag down a column to set a range, shift-click to set everything since the last click */
			var dragcol = null;			/* 'allstudies' or 'allanalyses' while dragging */
			var dragboxes = null;		/* the checkboxes in the column being dragged */
			var dragstate = false;		/* the checked state being applied */
			var dragindex = -1;			/* index of the last row set during the drag */
			var anchorcol = null;		/* column and row of the last click, for shift-click */
			var anchorindex = -1;
			var suppressclick = false;	/* the mousedown already set the checkbox, so cancel the browser's own toggle */

			function SetRange(boxes, from, to, state) {
				var lo = Math.min(from, to), hi = Math.max(from, to);
				for (var i = lo; i <= hi; i++) { boxes[i].checked = state; }
			}

			$("#analysistable").on("mousedown", "td.allstudies, td.allanalyses", function(e) {
				if (e.which != 1) return;
				if ($(e.target).closest("a").length) return; /* let the study link work normally */
				e.preventDefault(); /* no text selection while dragging */

				var col = $(this).hasClass("allstudies") ? "allstudies" : "allanalyses";
				var boxes = $("#analysistable td." + col + " > input[type='checkbox']");
				var cb = $(this).children("input[type='checkbox']")[0];
				var index = boxes.index(cb);
				if (index < 0) return;
				var state = !cb.checked;

				if (e.shiftKey && (anchorcol == col) && (anchorindex >= 0)) { SetRange(boxes, anchorindex, index, state); }
				else { cb.checked = state; }
				if (e.target == cb) { suppressclick = true; }

				dragcol = col; dragboxes = boxes; dragstate = state; dragindex = index;
				anchorcol = col; anchorindex = index;
			});

			$("#analysistable").on("mouseover", "td.allstudies, td.allanalyses", function() {
				if ((dragcol == null) || !$(this).hasClass(dragcol)) return;
				var index = dragboxes.index($(this).children("input[type='checkbox']")[0]);
				if ((index < 0) || (index == dragindex)) return;
				SetRange(dragboxes, dragindex, index, dragstate); /* fill any rows skipped by a fast mouse movement */
				dragindex = index; anchorindex = index;
			});

			$("#analysistable").on("click", "td.allstudies > input[type='checkbox'], td.allanalyses > input[type='checkbox']", function(e) {
				if (suppressclick) { e.preventDefault(); suppressclick = false; }
			});

			$(document).on("mouseup", function() {
				dragcol = null; dragboxes = null;
				setTimeout(function() { suppressclick = false; }, 0); /* in case the drag ended away from the starting checkbox and no click fired */
			});
		});
		</script>

		<table width="100%" class="tablepage">
			<tr>
				<td class="label"><?=$numrows?> analyses <? if (($searchuid != "") || ($searchstatus != "") || ($searchsuccess != "")) { echo "found"; } ?></td>
				<td style="text-align: right">
					<a class="ui basic green button" href="analysis.php?action=exportanalysiscsv&id=<?=(int)$id?>&searchuid=<?=urlencode($searchuid)?>&searchstatus=<?=urlencode($searchstatus)?>&searchsuccess=<?=urlencode($searchsuccess)?>&sortby=<?=urlencode($sortby)?>&sortorder=<?=urlencode($sortorder)?>" title="Export the entire list of analyses as a .csv">Export CSV</a>
				</td>
			</tr>
		</table>

		<script>
			function GetAnalysisNotes(id, analysisid){
				var analysisnotes = prompt("Enter notes for this analysis","");
				if (analysisnotes != null){
				  document.studieslist.analysisnotes.value = analysisnotes;
				  document.studieslist.action.value = 'setanalysisnotes';
				  document.studieslist.id.value = id;
				  document.studieslist.analysisid.value = analysisid;
				  document.studieslist.submit();
			   }
			}
		</script>

		<style>
			/* the page scrolls (single scrollbar); the header/filter rows stick to the top of the window and the action menu sticks to the bottom */
			.analysislist thead { position: sticky; top: 0; z-index: 2; }
			.analysislist thead tr.filterrow td { background-color: #fff; }
			.analysisactions.ui.bottom.attached.menu { position: sticky; bottom: 0; z-index: 3; background-color: #fff; }
			/* the sticky header and bottom bar each form their own stacking layer, so an open dropdown in one is
			   drawn under the other. Raise whichever one has the open dropdown */
			.analysislist thead:has(.ui.dropdown.active), .analysisactions.ui.bottom.attached.menu:has(.ui.dropdown.active) { z-index: 5; }
			/* 'With Selected' opens up or down, whichever has room (direction 'auto'), and scrolls if neither does. It is
			   aligned to the button's right edge so it can't run off the right of the window. (Not the 'left menu' class:
			   inside a menu bar that is a layout rule that forces the menu to display) */
			.analysisactions .withselected.ui.dropdown > .menu { max-height: 70vh; overflow-y: auto; left: auto; right: 0; }
			/* the whole checkbox cell is clickable/draggable */
			#analysistable td.allstudies, #analysistable td.allanalyses { cursor: pointer; }
			#analysistable td.allstudies:hover, #analysistable td.allanalyses:hover { box-shadow: inset 0 0 0 2px #2185d0; }
		</style>
		<div class="analysislist">
		<table id="analysistable" class="ui very compact small celled grey selectable top attached table">
			<form method="post" name="filteranalysis" id="filteranalysis" action="analysis.php" class="ui form">
			<input type="hidden" name="action" value="viewanalyses">
			<input type="hidden" name="id" value="<?=(int)$id?>">
			<input type="hidden" name="searchuid" value="<?=htmlspecialchars($searchuid ?? '', ENT_QUOTES)?>">
			<input type="hidden" name="searchstatus" value="<?=htmlspecialchars($searchstatus ?? '', ENT_QUOTES)?>">
			<input type="hidden" name="searchsuccess" value="<?=htmlspecialchars($searchsuccess ?? '', ENT_QUOTES)?>">
			<input type="hidden" name="sortby" value="<?=htmlspecialchars($sortby ?? '', ENT_QUOTES)?>">
			<input type="hidden" name="sortorder" value="<?=htmlspecialchars($sortorder ?? '', ENT_QUOTES)?>">
			<thead>
				<tr>
					<th align="left" <? if ($sortby == "studynum") { echo "style='background-color: #fff'"; } ?>>
						<input type="checkbox" id="studiesall">
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=studynum&sortorder=<?=$newsortorder?>">Study</a> <? if ($sortby == "studynum") { echo $sortarrow; } ?>
					</th>
					<th align="left" <? if ($sortby == "visit") { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=visit&sortorder=<?=$newsortorder?>">Visit</a> <? if ($sortby == "visit") { echo $sortarrow; } ?>
					</th>
					<th align="left" <? if ($sortby == "pipelineversion") { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=pipelineversion&sortorder=<?=$newsortorder?>">Pipeline<br>version</a>  <? if ($sortby == "pipelineversion") { echo $sortarrow; } ?>
					</th>
					<? if ($pipeline_level == 1) { ?>
					<th align="left" <? if ($sortby == "studydate") { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=studydate&sortorder=<?=$newsortorder?>">Study date</a> <? if ($sortby == "studydate") { echo $sortarrow; } ?>
					</th>
					<th align="left" <? if ($sortby == "numseries") { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=numseries&sortorder=<?=$newsortorder?>"># series</a> <? if ($sortby == "numseries") { echo $sortarrow; } ?>
					</th>
					<? } ?>
					<th align="left" <? if ($sortby == "status") { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=status&sortorder=<?=$newsortorder?>">Status</a> <? if ($sortby == "status") { echo $sortarrow; } ?><br><span class="tiny">flags</span>
					</th>
					<th align="left" <? if ($sortby == "successful") { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=successful&sortorder=<?=$newsortorder?>">Successful</a> <? if ($sortby == "successful") { echo $sortarrow; } ?>
					</th>
					<th align="left">Details</th>
					<!--<th align="left">Logs</th>
					<th align="left">Files</th>
					<th align="left">Download</th>
					<th align="left">Results</th>-->
					<th align="left">Notes</th>
					<th align="left" <? if ($sortby == "message") { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=message&sortorder=<?=$newsortorder?>">Message</a> <? if ($sortby == "message") { echo $sortarrow; } ?>
					</th>
					<th align="left" <? if ($sortby == "size") { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=size&sortorder=<?=$newsortorder?>">Size</a> <? if ($sortby == "size") { echo $sortarrow; } ?><br><span class="tiny">bytes</span>
					</th>
					<th align="left" <? if ($sortby == "hostname") { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=hostname&sortorder=<?=$newsortorder?>">Hostname</a> <? if ($sortby == "hostname") { echo $sortarrow; } ?>
					</th>
					<th align="left" <? if (($sortby == "setuptime") || ($sortby == "setupcompletedate")) { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=setuptime&sortorder=<?=$newsortorder?>">Setup time</a> <? if ($sortby == "setuptime") { echo $sortarrow; } ?><br>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=setupcompletedate&sortorder=<?=$newsortorder?>"><span class="tiny">completed date</span></a> <? if ($sortby == "setupcompletedate") { echo $sortarrow; } ?>
					</th>
					<th align="left" <? if (($sortby == "clustertime") || ($sortby == "clustercompletedate")) { echo "style='background-color: #fff'"; } ?>>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=clustertime&sortorder=<?=$newsortorder?>">Cluster time</a> <? if ($sortby == "clustertime") { echo $sortarrow; } ?><br>
						<a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&sortby=clustercompletedate&sortorder=<?=$newsortorder?>"><span class="tiny">completed date</span></a> <? if ($sortby == "clustercompletedate") { echo $sortarrow; } ?>
					</th>
					<th align="left" style="background-color: Lavender">Operations<br><input type="checkbox" id="analysesall"><span class="tiny">Select All</span></th>
				</tr>
				<tr class="filterrow">
					<td align="left">
						<div class="ui input">
							<input type="text" name="searchuid" placeholder="UID..." value="<?=htmlspecialchars($searchuid ?? '', ENT_QUOTES)?>">
						</div>
					</td>
					<td></td>
					<td></td>
					<td></td>
					<td></td>
					<td align="left">
						<select name="searchstatus" class="ui dropdown">
							<option value="" <? if ($searchstatus == "") { echo "selected"; } ?>>Select status...
							<option value="complete" <? if ($searchstatus == "complete") { echo "selected"; } ?>>Complete
							<option value="pending" <? if ($searchstatus == "pending") { echo "selected"; } ?>>Pending
							<option value="processing" <? if ($searchstatus == "processing") { echo "selected"; } ?>>Processing
							<option value="error" <? if ($searchstatus == "error") { echo "selected"; } ?>>Error
							<option value="submitted" <? if ($searchstatus == "submitted") { echo "selected"; } ?>>Submitted
							<option value="cancelled" <? if ($searchstatus == "cancelled") { echo "selected"; } ?>>Cancelled
							<option value="allothers" <? if ($searchstatus == "allothers") { echo "selected"; } ?>>All other status (ignored, etc)
						</select>
					</td>
					<td>
						<select name="searchsuccess" class="ui dropdown">
							<option value="" <? if ($searchsuccess == "") { echo "selected"; } ?>>Select success...
							<option value="1" <? if ($searchsuccess == "1") { echo "selected"; } ?>>Successful
							<option value="2" <? if ($searchsuccess == "2") { echo "selected"; } ?>>Not Successful
						</select>
					<td></td>
					<td></td>
					<td></td>
					<td></td>
					<td></td>
					<td></td>
					<td></td>
					<td style="background-color: Lavender"><input type="submit" name="btnSubmitFilter" value="Filter" class="ui blue button"></td>
				</tr>
			</thead>
			</form>
			<form method="post" name="studieslist" id="studieslist" action="analysis.php" class="ui form">
			<input type="hidden" name="action" value="deleteanalyses" id="studieslistaction">
			<input type="hidden" name="destination" value="" id="studieslistdestination">
			<input type="hidden" name="analysisnotes" value="">
			<input type="hidden" name="analysisid" id="analysisid" value="">
			<input type="hidden" name="id" value="<?=(int)$id?>">
			<input type="hidden" name="objecttype" value="analysis"> <!-- only read by packages.php (Add to Package) -->
			<script>
				/* post the checked analyses to the packages.php add form. The form has an input named
				   "action", which shadows form.action, so the target must be set with setAttribute.
				   Restore it right after submit() so a Back navigation leaves the form posting to
				   analysis.php again */
				function AddAnalysesToPackage() {
					var form = document.getElementById('studieslist');
					form.setAttribute('action', 'packages.php');
					document.getElementById('studieslistaction').value = 'addobject';
					form.submit();
					form.setAttribute('action', 'analysis.php');
				}
			</script>
			<tbody>
				<?
					$types = ''; $params = array();
					$sqlstring = GetAnalysisListSQL($id, $searchuid, $searchstatus, $searchsuccess, $sortby, $sortorder, $limitstart, $limitcount, $types, $params);
					//PrintSQL($sqlstring);
					$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
					mysqli_stmt_bind_param($stmt, $types, ...$params);
					$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
					mysqli_stmt_close($stmt);
					/* PHP 8: min()/max() on null or an empty array is fatal - initialize and guard */
					$numcomplete = 0;
					$analysistimes = array();
					$analysissizes = array();
					$clustertimes = array();
					while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
						$numcomplete += $row['analysis_iscomplete'];
						$analysistimes[] = $row['analysis_time'];
						$analysissizes[] = $row['analysis_disksize'];
						$clustertimes[] = $row['cluster_time'];
					}
					$minsize = count($analysissizes) ? min($analysissizes) : 0;
					$maxsize = count($analysissizes) ? max($analysissizes) : 0;
					$minanalysistime = count($analysistimes) ? min($analysistimes) : 0;
					$maxanalysistime = count($analysistimes) ? max($analysistimes) : 0;
					$minclustertime = count($clustertimes) ? min($clustertimes) : 0;
					$maxclustertime = count($clustertimes) ? max($clustertimes) : 0;

					/* rewind the result */
					mysqli_data_seek($result, 0);
					
					if (mysqli_num_rows($result) > 0) {
						while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
							$analysis_id = $row['analysis_id'];
							$analysis_qsubid = $row['analysis_qsubid'];
							$analysis_status = $row['analysis_status'];
							$analysis_numseries = $row['analysis_numseries'];
							$analysis_statusmessage = $row['analysis_statusmessage'];
							$analysis_statusdatetime = $row['analysis_statusdatetime'];
							$analysis_swversion = $row['analysis_swversion'];
							$analysis_iscomplete = $row['analysis_iscomplete'];
							$analysis_time = $row['analysis_time'];
							$analysis_size = $row['analysis_disksize'];
							$analysis_isbad = $row['analysis_isbad'];
							$analysis_rerunresults = $row['analysis_rerunresults'];
							$analysis_runsupplement = $row['analysis_runsupplement'];
							$notes = $row['analysis_notes'];
							$analysis_hostname = $row['analysis_hostname'];
							$cluster_time = $row['cluster_time'];
							$analysis_enddate = date('Y-m-d H:i',strtotime($row['analysis_enddate']));
							if ($row['analysis_clusterenddate'] == "") {
								$analysis_clusterenddate = "-";
							}
							else {
								$analysis_clusterenddate = date('Y-m-d H:i',strtotime($row['analysis_clusterenddate']));
							}
							$study_id = $row['study_id'];
							$study_num = $row['study_num'];
							$study_datetime = date('M j, Y H:i',strtotime($row['study_datetime']));
							$uid = $row['uid'];
							$visittype = $row['study_type'];
							$pipeline_version = $row['pipeline_version'];

							if ($analysis_status == "") { $analysis_status = "unknown"; }

							if ($notes == "") {
								$notestitle = "Click to create notes";
								$notescolor = "grey";
							}
							else {
								$notestitle = $notes;
								$notescolor = "red";
							}
							
							if ($analysis_status == "error") {
								$rowcolor = "#ffb3b3";
							}
							elseif ($analysis_isbad) {
								$rowcolor = "#f2d7d7";
							}
							else {
								$rowcolor = "";
							}
							
							/* get color index for the size */
							$sizeindex = 0;
							if ($analysis_size > 0) {
								$sizeindex = ($maxsize > $minsize) ? round(($analysis_size/($maxsize-$minsize))*100.0) : 0;
								if ($sizeindex > 100) { $sizeindex = 100; }
								$sizecolor = $colors[$sizeindex];
							}
							else { $sizecolor = "#fff"; }
					?>
					<tr bgcolor="<?=$rowcolor?>">
						<td class="allstudies" style="text-align:left"><input type="checkbox" name="studyid[]" value="<?=(int)$study_id?>">
							<a href="studies.php?id=<?=(int)$study_id?>"><?=htmlspecialchars($uid ?? '', ENT_QUOTES)?><?=htmlspecialchars($study_num ?? '', ENT_QUOTES)?></a></td>
						<td><?=htmlspecialchars($visittype ?? '', ENT_QUOTES)?></td>
						<td><?=htmlspecialchars($pipeline_version ?? '', ENT_QUOTES)?></td>
						<? if ($pipeline_level == 1) { ?>
						<td class="tiny"><?=htmlspecialchars($study_datetime ?? '', ENT_QUOTES)?></td>
						<td><?=htmlspecialchars($analysis_numseries ?? '', ENT_QUOTES)?></td>
						<? } ?>
						<td>
							<?
								if (($analysis_status == 'processing') && ($analysis_qsubid != 0)) {
									?>
									<a href="<?=$GLOBALS['cfg']['siteurl']?>/analysis.php?action=viewjob&id=<?=(int)$analysis_qsubid?>" title="Click to view SGE status">processing</a>
									<?
								}
								else {
									/* an error can happen before a job is submitted (qsubid 0), so don't report it as copying data */
									if (($analysis_qsubid == 0) && ($analysis_status != 'complete') && ($analysis_status != 'error') && ($analysis_status != 'cancelled')) {
										echo "[" . htmlspecialchars($analysis_status) . "] Copying data?";
									}
									else {
										$tip = "";
										switch ($analysis_status) {
											case 'pending':
												$tip = "Data has finished copying for this analysis, and job has been submitted. Waiting for the job to check in with NiDB";
												break;
											case 'complete':
												$tip = "Analysis is complete";
												break;
											case 'error':
												$tip = "An error occurred. See the status message and analysis logs for details";
												break;
											case 'cancelled':
												$tip = "The analysis was cancelled by a user. Its cluster job was stopped, or it was never submitted";
												break;
										}
										$statusstyle = ($analysis_status == 'error') ? "font-weight: bold; color: darkred; " : "";
										?><span style="<?=$statusstyle?>text-decoration: underline; text-decoration-style: dashed; text-decoration-color: #aaa" title="<?=$tip?>"><?=htmlspecialchars($analysis_status ?? '', ENT_QUOTES)?></span><?
									}
								}
								
								if ($analysis_runsupplement) { ?> <span class="tiny">supplement</span><? }
								if ($analysis_rerunresults) { ?> <span class="tiny">rerun results</span><? }
							?>
						</td>
						<td style="font-weight: bold; color: green">
							<? if ($analysis_iscomplete) { echo "&#x2713;"; } ?>
						</td>
						<? if ($analysis_status != "") { ?>
						<td class="center aligned">
							<a href="viewanalysis.php?action=viewgraph&analysisid=<?=(int)$analysis_id?>&studyid=<?=(int)$study_id?>&pipelineid=<?=(int)$id?>&pipelineversion=<?=(int)$pipeline_version?>" target="_viewgraph" title="View analysis information"><i class="large grey info circle icon"></i></a>
						</td>
						<? } else { ?>
						<td></td>
						<? } ?>
						<td class="center aligned">
							<span <? if ($canmanage) { ?>onClick="GetAnalysisNotes(<?=(int)$id?>, <?=(int)$analysis_id?>);" <? } ?>title="<?=htmlspecialchars($notestitle ?? '', ENT_QUOTES)?>"><i class="large <?=$notescolor?> pencil alternate icon"></i></span>
						</td>
						<td style="font-size:9pt; white-space:nowrap">
							<? $analysis_statusmessage = (string)($analysis_statusmessage ?? ''); if (strlen($analysis_statusmessage) > 50) { echo "<span title='" . htmlspecialchars($analysis_statusmessage, ENT_QUOTES) . "'>" . htmlspecialchars(substr($analysis_statusmessage, 0, 50)) . "...</span>"; } else { echo htmlspecialchars($analysis_statusmessage); } ?><br>
							<?
								/* progress bar for messages like 'Processing step 2 of 5' or 'Processing supplement step 2 of 5' */
								if (preg_match('/processing .*?step (\d+) of (\d+)/i', $analysis_statusmessage ?? '', $stepmatches) && ((int)$stepmatches[2] > 0)) {
									$stepnum = (int)$stepmatches[1];
									$steptotal = (int)$stepmatches[2];
							?>
							<img src="ajaxapi.php?action=horizontalchart&b=no&w=150&h=3&v=<?=$stepnum?>,<?=($steptotal-$stepnum)?>&c=666666,DDDDDD" style="margin:2px"><br>
							<? } ?>
							<span class="tiny"><?=htmlspecialchars($analysis_statusdatetime ?? '', ENT_QUOTES)?></span>
						</td>
						<td align="right" style="font-size:8pt; border-bottom: 5px solid <?=$sizecolor?>; margin-bottom:0px; padding-bottom:0px" valign="bottom">
							<?=number_format($analysis_size,0)?>
							<table cellspacing="0" cellpadding="0" border="0" width="100%" height="5px" style="margin-top:5px">
								<tr>
									<td width="100%" height="5px" style="background-color: <?=$sizecolor?>; height:5px; font-size: 1pt; border: 0px">&nbsp;</td>
								</tr>
							</table>
						</td>
						<td><?=htmlspecialchars($analysis_hostname ?? '', ENT_QUOTES)?></td>
						<td><?=htmlspecialchars($analysis_time ?? '', ENT_QUOTES)?><br><span class="tiny"><?=htmlspecialchars($analysis_enddate ?? '', ENT_QUOTES)?></span></td>
						<td><?=htmlspecialchars($cluster_time ?? '', ENT_QUOTES)?><br><span class="tiny"><?=htmlspecialchars($analysis_clusterenddate ?? '', ENT_QUOTES)?></span></td>
						<td class="allanalyses" style="background-color: Lavender; text-align: center"><input type="checkbox" name="analysisids[]" value="<?=(int)$analysis_id?>"></td>
					</tr>
					<? 
						}
					}
					else {
						?>
						<tr>
							<td colspan="18" class="center aligned" style="padding: 15px">No analyses found</td>
						</tr>
						<?
					}
					
				?>
				<script>
				function GetDestination(){
					var destination = prompt("Please enter a valid destination for the selected analyses",<?=json_encode("/home/" . ($GLOBALS['username'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>);
					if (destination != null){
					  document.studieslist.action='analysis.php';
					  $("#studieslistaction").attr("value", "copyanalyses");
					  $("#studieslistdestination").attr("value", destination);
					  document.studieslist.submit();
				   }
				}
				function GetDestination2(){
					var destination = prompt("Please enter a valid directory in which to create the 'data' directory and links",<?=json_encode("/home/" . ($GLOBALS['username'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>);
					if (destination != null){
					  document.studieslist.action='analysis.php';
					  $("#studieslistaction").attr("value", "createlinks");
					  $("#studieslistdestination").attr("value", destination);
					  document.studieslist.submit();
				   }
				}
				function DeleteAnalyses(){
					var yes = confirm("Are you absolutely sure you want to delete the selected analyses?");
					if (yes){
					  document.studieslist.action='analysis.php';
					  $("#studieslistaction").attr("value", "deleteanalyses");
					  document.studieslist.submit();
				   }
				}
				function CancelAnalyses(){
					var yes = confirm("Are you absolutely sure you want to cancel the selected analyses?");
					if (yes){
					  document.studieslist.action='analysis.php';
					  $("#studieslistaction").attr("value", "cancelanalyses");
					  document.studieslist.submit();
				   }
				}
				function MarkAnalysis(){
					document.studieslist.action='analysis.php';
					document.studieslist.submit();
				}
				</script>
			</tbody>
		</table>
		</div>
		
		<script>
			$(document).ready(function() {
				$('#popupbutton2').popup({
					popup : $('#popupmenu2'),
					on : 'click'
				});
			});
		</script>
		<div class="ui bottom attached menu analysisactions">
			<div class="item" href="studies.php?studyid=<?=(int)($studyid ?? 0)?>&action=displayfiles">
				<div class="ui action input">
					<?=CSRFTokenField()?> <!-- groups.php requires the token for addstudiestogroup -->
					<select name="studygroupid" class="ui selection dropdown">
						<option value="">Add to study group...
						<?
							$sqlstring = "select * from groups where group_type = 'study'";
							$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
							while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
								$groupid = $row['group_id'];
								$groupname = $row['group_name'];
								?>
								<option value="<?=(int)$groupid?>"><?=htmlspecialchars($groupname ?? '')?>
								<?
							}
						?>
					</select>
					<button class="ui button" type="submit" name="addtogroup" value="Add" onclick="document.studieslist.action='groups.php';document.studieslist.action.value='addstudiestogroup'">Add</button>
				</div>
			</div>
			
			<div class="right menu">
				<div class="ui icon floating dropdown button withselected" style="background-color: lavender">
					<i class="dropdown icon"></i>
					<span class="text">With Selected...</span>
					<div class="ui vertical menu">
						
						<? if ($canmanage) { ?>
						<div class="ui item" onclick="DeleteAnalyses()" title="<b style='color:orange'>Pipeline will be disabled. Wait until the deletions are complete before re-enabling the pipeline</b><br> This will delete the selected analyses, which will be regenerated using the latest pipeline version"><i class="red trash icon"></i> Delete</div>

						<div class="ui item" onclick="CancelAnalyses()" title="<b style='color:orange'>Pipeline will be disabled. Wait until the cancellations are complete before re-enabling the pipeline</b><br> This will cancel the selected analyses"><i class="red cancel icon"></i> Cancel job</div>
						<? } ?>
						
						<div class="ui item" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='copyanalyses'; GetDestination(); return;"><i class="copy icon"></i> Copy analyses to...</div>
						
						<div class="ui item" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='createlinks'; GetDestination2(); return;" title="Creates a directory called 'data' which contains links to all of the selected studies"><i class="linkify icon"></i> Create links...</div>

						<? if ($canmanage) { ?>
						<div class="ui item" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='rerunresults';document.studieslist.submit();" title="This will delete any existing results inserted into NiDB and re-run the results script">Re-run results script</div>

						<div class="ui item" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='runsupplement';document.studieslist.submit();" title="Run the script specified in the supplemental command script. This will not download new data or re-download existing data. It will only perform commands on the existing files in the analysis directory">Run supplement script</div>

						<div class="ui item" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='rechecksuccess';document.studieslist.submit();" title="This option will check the selected analyses against the 'successfully completed files' field and mark them as successful if the file(s) exist"><i class="clipboard check icon"></i>Recheck success</div>

						<div class="ui item" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='markbad'; MarkAnalysis()" title="Mark the analyses as bad so they will not be used in dependent pipelines"><i class="large red frown outline icon"></i> Mark bad</div>

						<div class="ui item" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='markgood'; MarkAnalysis()" title="Unmark an analysis as bad"><i class="large green smile outline icon"></i> Mark good</div>

						<div class="ui item" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='markcomplete'; MarkAnalysis()" title="Mark the analysis as complete. In case the job was killed or died outside of the pipeline system. Also clears pending jobs and any flags as 'run supplement' or 'rerun results'"><i class="tasks icon"></i> Mark complete</div>

						<div class="ui item" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='marksuccessful'; MarkAnalysis()" title="Mark the analysis as successful">Mark successful</div>

						<div class="ui item" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='markunsuccessful'; MarkAnalysis()" title="Mark the analysis as unsuccessful">Mark unsuccessful</div>
						<? } ?>
						
						<? if (UserPermissionAllowed('PACKAGES')) { ?>
						<div class="ui item" onclick="AddAnalysesToPackage()"><em data-emoji=":chipmunk:"></em>&nbsp; Add to Package</div>
						<? } ?>
					</div>
				</div>
			</div>
	
		</div>
		<div class="ui visble popup" id="popupmenu2">
			<h3 class="ui header">With Selected...</h3>
			
			<? if ($canmanage) { ?>
			<p><button class="ui fluid red button" type="submit" onclick="document.studieslist.action.value='deleteanalyses';return confirm('Are you absolutely sure you want to DELETE the selected analyses?')" title="<b style='color:pink'>Pipeline will be disabled. Wait until the deletions are compelte before reenabling the pipeline</b><Br> This will delete the selected analyses, which will be regenerated using the latest pipeline version"><i class="trash icon"></i> Delete</button></p>
			<? } ?>
			<br>
			
			<p><div class="ui fluid button" type="button" name="copyanalyses" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='copyanalyses'; GetDestination(); return;"><i class="copy icon"></i> Copy analyses to...</div></p>
			
			<p><div class="ui fluid button" type="button" name="createlinks" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='createlinks'; GetDestination2(); return;" title="Creates a directory called 'data' which contains links to all of the selected studies"><i class="linkify icon"></i> Create links...</div></p>

			<? if ($canmanage) { ?>
			<p><div class="ui fluid button" type="button" name="rerunresults" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='rerunresults';document.studieslist.submit();" title="This will delete any existing results inserted into NiDB and re-run the results script">Re-run results script</div></p>

			<p><div class="ui fluid button" name="runsupplement" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='runsupplement';document.studieslist.submit();" title="Run the script specified in the supplemental command script. This will not download new data or re-download existing data. It will only perform commands on the existing files in the analysis directory">Run supplement script</div></p>

			<p><div class="ui fluid button" type="button" name="rechecksuccess" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='rechecksuccess';document.studieslist.submit();" title="This option will check the selected analyses against the 'successfully completed files' field and mark them as successful if the file(s) exist"><i class="clipboard check icon"></i>Recheck success</div></p>

			<br>
			
			<p><div class="ui fluid button" name="markasbad" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='markbad'; MarkAnalysis()" title="Mark the analyses as bad so they will not be used in dependent pipelines"><i class="large red frown outline icon"></i> Mark bad</div></p>

			<p><div class="ui fluid button" name="markasgood" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='markgood'; MarkAnalysis()" title="Unmark an analysis as bad"><i class="large green smile outline icon"></i> Mark good</div></p>

			<p><div class="ui fluid button" name="markcomplete" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='markcomplete'; MarkAnalysis()" title="Mark the analysis as complete. In case the job was killed or died outside of the pipeline system. Also clears pending jobs and any flags as 'run supplement' or 'rerun results'"><i class="tasks icon"></i> Mark complete</div></p>

			<p><div class="ui fluid button" type="button" name="marksuccessful" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='marksuccessful'; MarkAnalysis()" title="Mark the analysis as successful">Mark successful</div></p>

			<p><div class="ui fluid button" type="button" name="markunsuccessful" onclick="document.studieslist.action='analysis.php';document.studieslist.action.value='markunsuccessful'; MarkAnalysis()" title="Mark the analysis as unsuccessful">Mark unsuccessful</div></p>
			<? } ?>
			
		</div>
		
		</form>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayFailedAnalysisList ---------- */
	/* -------------------------------------------- */
	function DisplayFailedAnalysisList($id, $numperpage, $pagenum) {

		/* check input parameters */
		if (!ValidID($id,'Pipeline ID')) { return; }

		/* show the change controls to users who may change at least some of these analyses (owner,
		   admins, project admins); the handlers check each analysis */
		$canmanage = (CanManagePipeline($id) || IsAnyProjectAdmin());
	
		$stmt = mysqli_prepare($GLOBALS['linki'], "select * from pipelines where pipeline_id = ?");
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
		mysqli_stmt_close($stmt);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$pipeline_name = $row['pipeline_name'];
		$desc = $row['pipeline_desc'];
		$pipeline_level = $row['pipeline_level'];
		$pipeline_status = $row['pipeline_status'];
		$pipeline_statusmessage = $row['pipeline_statusmessage'];
		$pipeline_laststart = $row['pipeline_laststart'];
		$pipeline_lastfinish = $row['pipeline_lastfinish'];
		$pipeline_lastcheck = $row['pipeline_lastcheck'];
		$isenabled = $row['pipeline_enabled'];
		$isdebug = $row['pipeline_debug'];
		
		DisplayPipelineStatus($pipeline_name, $desc, $isenabled, $isdebug, $id, "analysis", $pipeline_status, $pipeline_statusmessage, $pipeline_laststart, $pipeline_lastfinish, $pipeline_lastcheck);
		
		/* prep the pagination */
		$numperpage = (int)$numperpage;
		$pagenum = (int)$pagenum;
		if ($numperpage < 1) { $numperpage = 1000; }
		if ($pagenum < 1) { $pagenum = 1; }
		$limitstart = ($pagenum-1)*$numperpage;
		$limitcount = $numperpage;
		
		/* run the sql query here to get the row count */
		$sqlstring = "select *, timediff(analysis_enddate, analysis_startdate) 'analysis_time', timediff(analysis_clusterenddate, analysis_clusterstartdate) 'cluster_time' from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.pipeline_id = $id and analysis_status in ('NoMatchingSeries','NoMatchingStudies','NoMatchingStudyDependency','IncompleteDependency','BadDependency')";
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
		$numrows = mysqli_num_rows($result);
		$numpages = ceil($numrows/$numperpage);
		if ($pagenum > $numpages) { $pagenum = max(1, (int)$numpages); }
		?>
		<script type="text/javascript">
		$(function() {
			$("#studiesall").click(function() {
				var checked_status = this.checked;
				$(".allstudies").find("input[type='checkbox']").each(function() {
					this.checked = checked_status;
				});
			});
			$("#analysesall").click(function() {
				var checked_status = this.checked;
				$(".allanalyses").find("input[type='checkbox']").each(function() {
					this.checked = checked_status;
				});
			});
		});
		</script>
		<table class="tablepage" width="100%">
			<tr>
				<td class="label"><?=$numrows?> items</td>
				<td class="pagenum">Page <?=$pagenum?> of <?=$numpages?> <span class="tiny">(<?=$numperpage?>/page)</span></td>
				<td class="middle">&nbsp;</td>
				<td class="firstpage" title="First page"><a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&numperpage=<?=$numperpage?>&pagenum=1">&#171;</a></td>
				<td class="previouspage" title="Previous page"><a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&numperpage=<?=$numperpage?>&pagenum=<?=($pagenum-1)?>">&lsaquo;</a></td>
				<td title="Refresh page"><a href="" style="margin-left:20px; margin-right:20px; font-size:14pt">&#10227;</a></td>
				<td class="nextpage" title="Next page"><a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&numperpage=<?=$numperpage?>&pagenum=<?=($pagenum+1)?>">&rsaquo;</a></td>
				<td class="lastpage" title="Last page"><a href="analysis.php?action=viewanalyses&id=<?=(int)$id?>&numperpage=<?=$numperpage?>&pagenum=<?=$numpages?>">&#187;</a></td>
			</tr>
		</table>
		<form method="post" name="studieslist" action="analysis.php">
		<input type="hidden" name="action" value="deleteanalyses" id="studieslistaction">
		<input type="hidden" name="destination" value="" id="studieslistdestination">
		<input type="hidden" name="analysisnotes" value="">
		<input type="hidden" name="analysisid" value="">
		<input type="hidden" name="id" value="<?=(int)$id?>">
		
		<table id="analysistable" class="ui very compact small celled grey table">
			<thead>
				<tr>
					<th><input type="checkbox" id="studiesall"> Study</th>
					<? if ($pipeline_level == 1) { ?>
					<th>Study date</th>
					<? } ?>
					<th>Status</th>
					<th>Data log</th>
					<th style="color:darkred">Delete <input type="checkbox" id="analysesall"></th>
				</tr>
			</thead>
			<tbody>
				<?
					$stmt = mysqli_prepare($GLOBALS['linki'], "select * from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.pipeline_id = ? and a.analysis_status in ('NoMatchingSeries','NoMatchingStudies','NoMatchingStudyDependency','IncompleteDependency','BadDependency') order by a.analysis_status desc, study_datetime desc limit ?, ?");
					mysqli_stmt_bind_param($stmt, 'iii', $id, $limitstart, $limitcount);
					$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
					mysqli_stmt_close($stmt);
					while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
						$analysis_id = $row['analysis_id'];
						$analysis_qsubid = $row['analysis_qsubid'];
						$analysis_status = $row['analysis_status'];
						$analysis_numseries = $row['analysis_numseries'];
						$analysis_statusmessage = $row['analysis_statusmessage'];
						$analysis_statusdatetime = $row['analysis_statusdatetime'];
						//$analysis_datalog = $row['analysis_datalog'];
						$notes = $row['analysis_notes'];
						$analysis_hostname = $row['analysis_hostname'];
						$analysis_enddate = date('Y-m-d H:i',strtotime($row['analysis_enddate']));
						$analysis_clusterenddate = date('Y-m-d H:i',strtotime($row['analysis_clusterenddate']));
						$study_id = $row['study_id'];
						$study_num = $row['study_num'];
						$study_datetime = date('M j, Y H:i',strtotime($row['study_datetime']));
						$uid = $row['uid'];
						$pipeline_dependency = $row['pipeline_dependency'];
						
						$stmtA = mysqli_prepare($GLOBALS['linki'], "select pipeline_name from pipelines where pipeline_id = ?");
						mysqli_stmt_bind_param($stmtA, 'i', $pipeline_dependency);
						$resultA = MySQLiBoundQuery($stmtA,__FILE__,__LINE__);
						mysqli_stmt_close($stmtA);
						$rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC);
						$pipeline_dep_name = $rowA['pipeline_name'];
				?>
				<tr>
					<td class="allstudies" style="text-align:left"><input type="checkbox" name="studyid[]" value="<?=(int)$study_id?>"><a href="studies.php?id=<?=(int)$study_id?>"><?=htmlspecialchars($uid ?? '', ENT_QUOTES)?><?=htmlspecialchars($study_num ?? '', ENT_QUOTES)?></a></td>
					<? if ($pipeline_level == 1) { ?>
					<td class="tiny"><?=htmlspecialchars($study_datetime ?? '', ENT_QUOTES)?></td>
					<? } ?>
					<td><?=htmlspecialchars($analysis_status ?? '', ENT_QUOTES)?></td>
					<td>
						<a href="viewanalysis.php?action=viewgraph&analysisid=<?=(int)$analysis_id?>&studyid=<?=(int)$study_id?>&pipelineid=<?=(int)$id?>&pipelineversion=<?=(int)$pipeline_version?>" target="_viewgraph" title="View analysis graph">View log</a>
					</td>
					<td class="allanalyses" align="right"><input type="checkbox" name="analysisids[]" value="<?=(int)$analysis_id?>"></td>
				</tr>
				<? 
					}
				?>
				<tr style="color: #444; font-size:12pt; font-weight:bold">
					<td colspan="3" valign="top" style="background-color: #fff">
						<table>
						<tr>
							<td valign="top" style="color: #444; font-size:12pt; font-weight:bold; border-top:none">
								Studies group
							</td>
							<td valign="top" style="border-top:none">
								<?=CSRFTokenField()?> <!-- groups.php requires the token for addstudiestogroup -->
								<select name="studygroupid" style="width:150px">
									<?
										$sqlstring = "select * from groups where group_type = 'study'";
										$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
										while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
											$groupid = $row['group_id'];
											$groupname = $row['group_name'];
											?>
											<option value="<?=(int)$groupid?>"><?=htmlspecialchars($groupname ?? '')?>
											<?
										}
									?>
								</select>
								<input type="submit" name="addtogroup" value="Add" onclick="document.studieslist.action='groups.php';document.studieslist.action.value='addstudiestogroup'">
							</td>
						</tr>
						</table>
					</td>
					<td colspan="2" align="right" style="background-color: #fff; font-size: 12pt">
					<? if ($canmanage) { ?>
					With selected:&nbsp;<br><br>
					<input type="submit" value="Delete" style="border: 1px solid red; background-color: pink; width:150px; margin:4px" onclick="document.studieslist.action.value='deleteanalyses';return confirm('Are you absolutely sure you want to DELETE the selected (failed) analyses?')" title="<b style='color:pink'>Pipeline will be disabled until the deletion is finished</b><Br> This will delete the selected analyses, which will be regenerated using the latest pipeline version">
					<? } ?>
					</td>
				</tr>
			</tbody>
		</table>
		</form>
		<?
	}


	

	/* -------------------------------------------- */
	/* ------- DisplayLogs ------------------------ */
	/* -------------------------------------------- */
	function DisplayLogs($id, $analysisid) {

		/* check input parameters */
		if (!ValidID($analysisid,'Analysis ID')) { return; }
		
		$stmt = mysqli_prepare($GLOBALS['linki'], "select * from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id left join pipelines e on e.pipeline_id = a.pipeline_id where a.analysis_id = ?");
		mysqli_stmt_bind_param($stmt, 'i', $analysisid);
		$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
		mysqli_stmt_close($stmt);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$uid = $row['uid'];
		$studynum = $row['study_num'];
		$pipelinename = $row['pipeline_name'];
		$pipelineid = $row['pipeline_id'];
		$pipelineversion = $row['pipeline_version'];
		$pipeline_level = $row['pipeline_level'];
		$pipelinedirectory = $row['pipeline_directory'];

		/* get list of steps for the appropriate version */
		$commands = array('reg' => array(), 'supp' => array());
		$descriptions = array('reg' => array(), 'supp' => array());
		$stmt = mysqli_prepare($GLOBALS['linki'], "select * from pipeline_steps where pipeline_id = ? and pipeline_version = ?");
		mysqli_stmt_bind_param($stmt, 'ii', $pipelineid, $pipelineversion);
		$result = MySQLiBoundQuery($stmt,__FILE__,__LINE__);
		mysqli_stmt_close($stmt);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$ps_command = $row['ps_command'];
			$ps_description = $row['ps_description'];
			$ps_supplement = $row['ps_supplement'];
			$ps_order = $row['ps_order'] - 1;
			if ($ps_supplement) {
				$descriptions['supp'][$ps_order] = $ps_description;
				$commands['supp'][$ps_order] = $ps_command;
			}
			else {
				$descriptions['reg'][$ps_order] = $ps_description;
				$commands['reg'][$ps_order] = $ps_command;
			}
		}
		
		/* build the correct path */
		if (($pipeline_level == 1) && ($pipelinedirectory == "")) {
			$path = $GLOBALS['cfg']['analysisdir'] . "/$uid/$studynum/$pipelinename/pipeline";
		}
		elseif (($pipeline_level == 0) || ($pipelinedirectory != "")) {
			$path = $GLOBALS['cfg']['mountdir'] . "/$pipelinedirectory/$uid/$studynum/$pipelinename/pipeline";
		}
		else {
			$path = $GLOBALS['cfg']['groupanalysisdir'] . "/$pipelinename/pipeline";
		}
		
		/* check if the path exists */
		if (file_exists($path)) {
			?>
			Showing log files from <b><?=htmlspecialchars($path)?></b>
			<br><br>
			<?
			$files = scandir($path);
			if (!is_array($files)) { $files = array(); } /* PHP 8: scandir() can return false; array_diff(false) is fatal */
			$logs = array_diff($files, array('..', '.'));
			natsort($logs);
			foreach ($logs as $log) {
				$file = file_get_contents("$path/$log");
				$size = filesize("$path/$log");
				$filedate = date ("F d Y H:i:s.", filemtime("$path/$log"));
				echo htmlspecialchars("$path/$log") . "<br>";
				$desc = "";
				if (preg_match('/^step(\d*)\.log/', $log, $matches)) {
					$step = $matches[1];
					$desc = $descriptions['reg'][$step] ?? '';
				}
				elseif (preg_match('/^supplement-step(\d*)\.log/', $log, $matches)) {
					$step = $matches[1];
					$desc = $descriptions['supp'][$step] ?? '';
				}
				?>
				<details>
					<summary><b><?=htmlspecialchars($log)?></b> <span class="tiny"><?=number_format((int)$size)?> bytes - <?=$filedate?> &nbsp; <span style="color: darkred;"><?=htmlspecialchars($desc ?? '')?></span></span></summary>
					<pre style="font-size:9pt; background-color: #EEEEEE">
<?=htmlspecialchars((string)$file)?>
					</pre>
				</details>
				<?
			}
		}
		else {
			echo "<b>" . htmlspecialchars($path) . " does not exist</b><br><br>Perhaps data is still being downloaded by the pipeline.pl program?<br>";
		}
	}




	/* -------------------------------------------- */
	/* ------- DisplayJob ------------------------- */
	/* -------------------------------------------- */
	function DisplayJob($id) {
		/* $id goes on a shell command line, so it must be a plain positive integer (a loose "== 0" check let
		   values like "1;<command>" through on both PHP 7 and 8) */
		$id = trim((string)$id);
		if (!ctype_digit($id) || ((int)$id < 1)) {
			echo "Invalid cluster job ID";
		}
		else {
			$id = (int)$id;
			$systemstring = "ssh " . escapeshellarg($GLOBALS['cfg']['clustersubmithost']) . " qstat -j $id";
			$out = shell_exec($systemstring);
			PrintVariable($out,'output');
		}
	}
	
?>

<? include("footer.php") ?>
