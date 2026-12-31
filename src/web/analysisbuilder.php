<?
 // ------------------------------------------------------------------------------
 // NiDB analysisbuilder.php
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
	//ob_implicit_flush();

	define("LEGIT_REQUEST", true);
	
	session_start();
	require "functions.php";
	require "includes_php.php";
	
	//PrintVariable($_POST);
	//PrintVariable($_SESSION);
	
	/* ----- setup variables ----- */
	/* saving and deleting a saved search change the database, so they need POST + the CSRF token */
	$action = GetSafeAction(array("savesearch", "deletesavedsearch"));
	$projectid = (int)GetVariable("projectid");
	$enrollmentid = (int)GetVariable("enrollmentid");

	$savedsearchname = GetVariable("savedsearchname");
	$savedsearchid = (int)GetVariable("savedsearchid");
	
	$a = array(); /* have the variable ready in case we're loading a saved search */
	
	$a['mr_protocols'] = GetVariable("mr_protocols");
    $a['eeg_protocols'] = GetVariable("eeg_protocols");
    $a['et_protocols'] = GetVariable("et_protocols");
    /* these are multi-select ([]) fields; GetVariable() returns NULL when none are submitted,
       which throws a TypeError in in_array()/foreach under PHP 8. Force them to arrays. */
    if (!is_array($a['mr_protocols']))  $a['mr_protocols']  = array();
    if (!is_array($a['eeg_protocols'])) $a['eeg_protocols'] = array();
    if (!is_array($a['et_protocols']))  $a['et_protocols']  = array();
    $a['pipelineid'] = GetVariable("pipelineid");
    $a['pipelineresultname'] = GetVariable("pipelineresultname");
    $a['pipelineseriesdatetime'] = GetVariable("pipelineseriesdatetime");
    $a['includeprotocolparms'] = GetVariable("includeprotocolparms");
    $a['includemrqa'] = GetVariable("includemrqa");
    $a['groupmrbyvisittype'] = GetVariable("groupmrbyvisittype");
    $a['includeallobservations'] = GetVariable("includeallobservations");
    $a['observationname'] = GetVariable("observationname");
    $a['includeallinterventions'] = GetVariable("includeallinterventions");
    $a['includeinterventiondetails'] = GetVariable("includeinterventiondetails");
    $a['interventionname'] = GetVariable("interventionname");
    $a['includetimesincedose'] = GetVariable("includetimesincedose");
    $a['dosevariable'] = GetVariable("dosevariable");
    $a['dosetimerange'] = GetVariable("dosetimerange");
    $a['dosedisplaytime'] = GetVariable("dosedisplaytime");
    $a['groupbydate'] = GetVariable("groupbydate");
    $a['includeemptysubjects'] = GetVariable("includeemptysubjects");
    $a['blankvalueplaceholder'] = GetVariable("blankvalueplaceholder");
    $a['missingvalueplaceholder'] = GetVariable("missingvalueplaceholder");
    $a['includeduration'] = GetVariable("includeduration");
    $a['includeenddate'] = GetVariable("includeenddate");
    $a['includeheightweight'] = GetVariable("includeheightweight");
    $a['reportformat'] = GetVariable("reportformat");
    $a['outputformat'] = GetVariable("outputformat");
	$a['collapsevariables'] = GetVariable("collapsevariables");
	$a['collapsebyexpression'] = GetVariable("collapsebyexpression");
	$a['pinnedvariable'] = trim(GetVariable("pinnedvariable"));
	$a['distancevariable'] = trim(GetVariable("distancevariable"));
	
	/* determine action */
	switch ($action) {
		case 'savesearch':
			/* PRG: process the mutating POST, stash its output as a flash, then
			   redirect to a GET so a refresh/Back can't re-submit */
			ob_start();
			SaveSearch($projectid, $savedsearchname, $a);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo("analysisbuilder.php?projectid=$projectid");
			break;
		case 'deletesavedsearch':
			ob_start();
			DeleteSavedSearch($savedsearchid);
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo("analysisbuilder.php");
			break;
		case 'usesavedsearch':
			$a = LoadSavedSearch($savedsearchid);
			$projectid = (int)($a['projectid'] ?? 0);
			break;
	}

	/* Permissions (decision 2026-11-17): reports contain raw data (observations, interventions, imaging
	   protocols), so they need View Data on the selected project. The option lists are filled from the
	   selected project only, so without View Data they are empty */
	$projecterror = "";
	if (($projectid > 0) && !CanReportProject($projectid)) {
		$projecterror = "You do not have View Data permissions on the selected project";
		$projectid = 0;
	}
	
	/* perform the default operation for this page, which is to display the search criteria and results */
	if ($a['outputformat'] == "csv") {
		if ($a['reportformat'] == "long") {

			PrintVariable($a['pinnedvariable']);
			
			if ($a['pinnedvariable'] == "") {
				list($h, $t, $n) = CreateLongReport($projectid, $a);
				PrintCSV($h,$t,'long');
			}
			else {
				list($h, $t, $n) = TimelineCorrelationReport($projectid, $a);
				PrintCSV($h,$t,'long');
			}
		}
		else {
			/* only the long format is offered (there is no wide report) */
			list($h, $t, $n) = CreateLongReport($projectid, $a);
			PrintCSV($h,$t,'long');
		}
		exit(0);
	}
	?>

	<html>
		<head>
			<link rel="icon" type="image/png" href="images/squirrel.png">
			<title>NiDB - Analysis report builder</title>
		</head>

	<body>
		<div id="wrapper">
	<?
	/* requires don't work inside of functions */
	require "includes_html.php";
	require "menu.php";
	ShowFlashMessage();
	if ($projecterror != "") { Error($projecterror); }
	DisplayAnalysisSummaryBuilder($projectid, $savedsearchid, $a);
	
	
	/* ------------------------------------ functions ------------------------------------ */

	/* -------------------------------------------- */
	/* ------- CanReportProject ------------------- */
	/* -------------------------------------------- */
	/* true if the current user has View Data on $projectid (admins have it on every project) */
	function CanReportProject($projectid) {
		$projectid = (int)$projectid;
		if ($projectid < 1)
			return false;
		$perms = GetCurrentUserProjectPermissions(array($projectid));
		return (GetPerm($perms, 'viewdata', $projectid) == 1);
	}


	/* -------------------------------------------- */
	/* ------- DeleteSavedSearch ------------------ */
	/* -------------------------------------------- */
	/* deletes one of the current user's saved searches */
	function DeleteSavedSearch($savedsearchid) {
		$savedsearchid = (int)$savedsearchid;
		$userid = (int)$_SESSION['userid'];

		$stmt = mysqli_prepare($GLOBALS['linki'], "delete from saved_search where savedsearch_id = ? and user_id = ?");
		mysqli_stmt_bind_param($stmt, 'ii', $savedsearchid, $userid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__);
		$deleted = mysqli_stmt_affected_rows($stmt);
		mysqli_stmt_close($stmt);

		if ($deleted > 0)
			Notice("Saved search deleted");
		else
			Error("Saved search not found");
	}
	
	
	/* -------------------------------------------- */
	/* ------- SaveSearch ------------------------- */
	/* -------------------------------------------- */
	function SaveSearch($projectid, $savedsearchname, $a) {
		$userid = (int)$_SESSION['userid'];
		$savedsearchname = trim((string)$savedsearchname);
		if ($savedsearchname == "") {
			Error("Saved search name is blank");
			return;
		}

		/* comma-joined protocol lists are stored in a single column; bound as one
		   string each, so no per-element escaping is needed */
		$MRprotocols  = implode2(",", $a['mr_protocols']);
		$EEGprotocols = implode2(",", $a['eeg_protocols']);
		$ETprotocols  = implode2(",", $a['et_protocols']);

		/* blank flag/checkbox values map to SQL NULL in these (unquoted) columns */
		$nn = function($v) { return (($v === "") || ($v === null)) ? null : $v; };
		/* multi-select fields arrive as arrays; store them comma-joined like the protocol lists */
		$join = function($v) { return is_array($v) ? implode2(",", $v) : $v; };

		/* shared value list, in the same column order used by both the UPDATE and
		   INSERT below (from search_mrincludeprotocolparams .. search_outputformat) */
		$vals = array(
			$nn($a['includeprotocolparms']),
			$nn($a['includemrqa']),
			($a['groupmrbyvisittype'] === "" ? "null" : $a['groupmrbyvisittype']),
			$MRprotocols,
			$EEGprotocols,
			$ETprotocols,
			$nn($join($a['pipelineid'])),
			$a['pipelineresultname'],
			$a['pipelineseriesdatetime'],
			$join($a['observationname']),
			$nn($a['includeallobservations']),
			$join($a['interventionname']),
			$nn($a['includeallinterventions']),
			$nn($a['includeinterventiondetails']),
			$nn($a['includetimesincedose']),
			$join($a['dosevariable']),
			$a['dosetimerange'],
			$a['dosedisplaytime'],
			$a['groupbydate'],
			$nn($a['collapsevariables']),
			$a['collapsebyexpression'],
			$nn($a['includeemptysubjects']),
			$a['blankvalueplaceholder'],
			$a['missingvalueplaceholder'],
			$nn($a['includeduration']),
			$nn($a['includeenddate']),
			$nn($a['includeheightweight']),
			null, /* search_includedob: DOB is no longer offered in reports */
			$a['reportformat'],
			$a['outputformat'],
		);

		/* names are per user (unique key on user_id, saved_name), so only look at this user's searches */
		$stmt = mysqli_prepare($GLOBALS['linki'], "select savedsearch_id from saved_search where saved_name = ? and user_id = ?");
		mysqli_stmt_bind_param($stmt, 'si', $savedsearchname, $userid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
		$exists = ($result && (mysqli_num_rows($result) > 0));
		$row = $exists ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);

		if ($exists) {
			$savedsearchid = $row['savedsearch_id'];

			$sqlstring = "update saved_search
			set user_id = ?,
			saved_datetime = now(),
			search_projectid = ?,
			search_mrincludeprotocolparams = ?,
			search_mrincludeqa = ?,
			search_groupmrbyvisittype = ?,
			search_mrprotocol = ?,
			search_eegprotocol = ?,
			search_etprotocol = ?,
			search_pipelineid = ?,
			search_pipelineresultname = ?,
			search_pipelineseries = ?,
			search_observationname = ?,
			search_includeallobservations = ?,
			search_interventionname = ?,
			search_includeallinterventions = ?,
			search_includeinterventiondetails = ?,
			search_includetimesincedose = ?,
			search_dosevariable = ?,
			search_groupdosetime = ?,
			search_displaytime = ?,
			search_groupbyeventdate = ?,
			search_collapsevariables = ?,
			search_collapseexpression = ?,
			search_includeemptysubjects = ?,
			search_blankvalue = ?,
			search_missingvalue = ?,
			search_includeeventduration = ?,
			search_includeendate = ?,
			search_includeheightweight = ?,
			search_includedob = ?,
			search_reportformat = ?,
			search_outputformat = ?
			where savedsearch_id = ? and user_id = ?";
			$params = array_merge(array($userid, $projectid), $vals, array($savedsearchid, $userid));
			$types = str_repeat('s', count($params) - 2) . 'ii';
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, $types, ...$params);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
			mysqli_stmt_close($stmt);

			Notice("Search updated <b>" . htmlspecialchars($savedsearchname) . "</b>");
		}
		else {
			$sqlstring = "insert into saved_search (
			user_id,saved_datetime, saved_name, search_projectid, search_mrincludeprotocolparams, search_mrincludeqa, search_groupmrbyvisittype, search_mrprotocol, search_eegprotocol, search_etprotocol, search_pipelineid, search_pipelineresultname, search_pipelineseries, search_observationname, search_includeallobservations, search_interventionname, search_includeallinterventions, search_includeinterventiondetails, search_includetimesincedose, search_dosevariable, search_groupdosetime, search_displaytime, search_groupbyeventdate, search_collapsevariables, search_collapseexpression, search_includeemptysubjects, search_blankvalue, search_missingvalue, search_includeeventduration, search_includeendate, search_includeheightweight, search_includedob, search_reportformat, search_outputformat)
			values (?, now(), " . implode(", ", array_fill(0, 32, '?')) . ")";
			$params = array_merge(array($userid, $savedsearchname, $projectid), $vals);
			$types = str_repeat('s', count($params));
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, $types, ...$params);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
			mysqli_stmt_close($stmt);

			Notice("Search saved <b>" . htmlspecialchars($savedsearchname) . "</b>");
		}

	}
	
	
	/* -------------------------------------------- */
	/* ------- LoadSavedSearch -------------------- */
	/* -------------------------------------------- */
	function LoadSavedSearch($savedsearchid) {
		$savedsearchid = (int)$savedsearchid;

		$a = array();

		/* split a stored comma-joined multi-select back into an array. searches saved before
		   this was fixed hold the literal string 'Array', which is dropped */
		$split = function($v) {
			$out = array();
			foreach (explode(",", $v ?? '') as $item) {
				$item = trim($item);
				if (($item != "") && ($item != "Array"))
					$out[] = $item;
			}
			/* empty -> "" so the report's ($a[...] != "") checks treat it as not selected */
			return (count($out) > 0) ? $out : "";
		};

		if ($savedsearchid != 0) {
			/* only the current user's own saved searches */
			$userid = (int)$_SESSION['userid'];
			$stmt = mysqli_prepare($GLOBALS['linki'], "select * from saved_search where savedsearch_id = ? and user_id = ?");
			mysqli_stmt_bind_param($stmt, 'ii', $savedsearchid, $userid);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			mysqli_stmt_close($stmt);
			if (!$row) {
				Error("Saved search not found");
				return $a;
			}

			$a['projectid'] = $row['search_projectid'];
			$a['mr_protocols'] = explode(",", $row['search_mrprotocol']);
			$a['eeg_protocols'] = explode(",", $row['search_eegprotocol']);
			$a['et_protocols'] = explode(",", $row['search_etprotocol']);
			$a['pipelineid'] = $split($row['search_pipelineid']);
			$a['pipelineresultname'] = $row['search_pipelineresultname'];
			$a['pipelineseriesdatetime'] = $row['search_pipelineseries'];
			$a['includeprotocolparms'] = $row['search_mrincludeprotocolparams'];
			$a['includemrqa'] = $row['search_mrincludeqa'];
			$a['groupmrbyvisittype'] = $row['search_groupmrbyvisittype'];
			$a['includeallobservations'] = $row['search_includeallobservations'];
			$a['observationname'] = $split($row['search_observationname']);
			$a['includeallinterventions'] = $row['search_includeallinterventions'];
			$a['includeinterventiondetails'] = $row['search_includeinterventiondetails'];
			$a['interventionname'] = $split($row['search_interventionname']);
			$a['includetimesincedose'] = $row['search_includetimesincedose'];
			$a['dosevariable'] = $split($row['search_dosevariable']);
			$a['dosetimerange'] = $row['search_groupdosetime'];
			$a['dosedisplaytime'] = $row['search_displaytime'];
			$a['groupbydate'] = $row['search_groupbyeventdate'];
			$a['includeemptysubjects'] = $row['search_includeemptysubjects'];
			$a['reportformat'] = $row['search_reportformat'];
			$a['outputformat'] = $row['search_outputformat'];
			$a['collapsevariables'] = $row['search_collapsevariables'];
			$a['collapsebyexpression'] = $row['search_collapseexpression'];
			$a['blankvalueplaceholder'] = $row['search_blankvalue'];
			$a['missingvalueplaceholder'] = $row['search_missingvalue'];
			$a['savedsearchname'] = $row['saved_name'];
			
			$a['includeduration'] = $row['search_includeeventduration'];
			$a['includeenddate'] = $row['search_includeendate'];
			$a['includeheightweight'] = $row['search_includeheightweight'];
		}
		
		return $a;
	}
	

	/* -------------------------------------------- */
	/* ------- DisplayAnalysisSummaryBuilder ------ */
	/* -------------------------------------------- */
	function DisplayAnalysisSummaryBuilder($projectid, $savedid, $a) {
		
		$projectid = mysqli_real_escape_string($GLOBALS['linki'], $projectid);

		if ($a['blankvalueplaceholder'] == "")
			$a['blankvalueplaceholder'] = "BlankValue";
		//if ($a['missingvalueplaceholder'] == "")
		//	$a['missingvalueplaceholder'] = "MissingValue";
		
		?>
		<script>
			$(document).ready(function(){
				$('#pageloading').hide();
				document.getElementById("resultsTable").style.height = screen.availHeight * 0.75;
			});

			window.onload = function exampleFunction() { 
				//console.log('The Script will load now.');
				CheckForInterventionCriteria();
				CheckForEEGCriteria();
				CheckForETCriteria();
				CheckForMRICriteria();
				CheckForObservationCriteria();
				CheckForPipelineCriteria();
			}
			
			/* MRI */
			function CheckForMRICriteria() {
				if ( (document.getElementById("includeprotocolparms").checked == true) || (document.getElementById("includemrqa").checked == true) || (document.getElementById("groupmrbyvisittype").checked == true) || (document.getElementById("mr_protocols").value != "") ) {
					document.getElementById("mriIndicator").innerHTML = "<div class='ui small yellow label'><i class='black tasks icon'></i>has search criteria</div>";
				}
				else {
					document.getElementById("mriIndicator").innerHTML = "";
				}
			}
			
			/* EEG */
			function CheckForEEGCriteria() {
				if (document.getElementById("eeg_protocols").value != "") {
					document.getElementById("eegIndicator").innerHTML = "<div class='ui small yellow label'><i class='black tasks icon'></i>has search criteria</div>";
				}
				else {
					document.getElementById("eegIndicator").innerHTML = "";
				}
			}
			
			/* ET */
			function CheckForETCriteria() {
				if (document.getElementById("et_protocols").value != "") {
					document.getElementById("etIndicator").innerHTML = "<div class='ui small yellow label'><i class='black tasks icon'></i>has search criteria</div>";
				}
				else {
					document.getElementById("etIndicator").innerHTML = "";
				}
			}
			
			/* pipeline */
			function CheckForPipelineCriteria() {
				if ( (document.getElementById("pipelineresultname").value != "") || (document.getElementById("pipelineseriesdatetime").value != "") ) {
					document.getElementById("pipelineIndicator").innerHTML = "<div class='ui small yellow label'><i class='black tasks icon'></i>has search criteria</div>";
				}
				else {
					document.getElementById("pipelineIndicator").innerHTML = "";
				}
			}
			
			/* observation */
			function CheckForObservationCriteria() {
				if ((document.getElementById("observationname").value != "") || (document.getElementById("includeallobservations").checked == true) ) {
					document.getElementById("observationIndicator").innerHTML = "<div class='ui small yellow label'><i class='black tasks icon'></i>has search criteria</div>";
				}
				else {
					document.getElementById("observationIndicator").innerHTML = "";
				}
			}

			/* interventions */
			function CheckForInterventionCriteria() {
				if ((document.getElementById("interventionname").value != "") || (document.getElementById("includeallinterventions").checked == true) || (document.getElementById("includeinterventiondetails").checked == true) || (document.getElementById("includetimesincedose").checked == true) || (document.getElementById("dosevariable").checked == true) ) {
					document.getElementById("interventionIndicator").innerHTML = "<div class='ui small yellow label'><i class='black tasks icon'></i>has search criteria</div>";
				}
				else {
					document.getElementById("interventionIndicator").innerHTML = "";
				}
			}
			
		</script>
		<style>
			.indicator { font-size: smaller; padding-left: 10px; white-space: nowrap; }
			input { padding: 3px; }
		</style>		

		<div class="ui grey secondary inverted segment">
			<div class="ui very compact grid">
				<div class="ui four wide column">
					<h2 class="ui inverted header">Analysis Builder</h2>
				</div>
				<div class="ui eight wide column">
					<div style="text-align: center; width: 100%" id="pageloading">
						<i class="large inverted blue spinner loading icon"></i> Loading...
					</div>
				</div>
				<div class="ui four wide right aligned column">
					<form method="post" action="analysisbuilder.php" class="ui form">
						<input type="hidden" name="action" value="usesavedsearch" id="savedsearchaction">
						<?=CSRFTokenField()?>
						<div class="ui fluid action input">
							<select name="savedsearchid" class="ui fluid dropdown" required>
								<option value="">Select saved search...
								<?
								$result = ABQuery("select * from saved_search where user_id = ?", array((int)$_SESSION['userid']), __LINE__);
								while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
									$savedsearchid = $row['savedsearch_id'];
									$savedname = $row['saved_name'];
									if ($savedid == $savedsearchid) {
										$selected = "selected";
									}
									else {
										$selected = "";
									}
									?>
									<option value="<?=(int)$savedsearchid?>" <?=$selected?>><?=htmlspecialchars($savedname ?? '', ENT_QUOTES)?></option>
									<?
								}
								?>
							</select>
							<button class="ui button">Use saved search</button>
							<button class="ui red basic icon button" title="Delete the selected saved search" onClick="if (!confirm('Delete the selected saved search?')) return false; document.getElementById('savedsearchaction').value = 'deletesavedsearch'; return true;"><i class="trash alternate icon"></i></button>
						</div>
					</form>
				</div>
			</div>
		</div>

		<?
		//if (($projectid == '') || ($projectid == 0)) {
			//return;
		//}
		?>

		<div class="ui grid">
			<div class="ui four wide column">

					<div class="ui styled segment">
						<form method="post" name="analysisbuilder" action="analysisbuilder.php" class="ui small form">
						<input type="hidden" name="action" value="viewanalysissummary">
						<?=CSRFTokenField()?>
						<input type="hidden" name="projectid" value="<?=(int)$projectid?>">

						<div class="ui fluid labeled input">
							<div class="ui label">
							Project
							</div>
							<select name="projectid" class="ui fluid search dropdown" required>
								<option value="">Select Project...</option>
								<?
									/* only projects in this instance the user has View Data on */
									$projectrows = array();
									$result = ABQuery("select project_id, project_name, project_costcenter from projects where instance_id = ? order by project_name", array((int)$_SESSION['instanceid']), __LINE__);
									while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
										$projectrows[] = $row;
									}
									$projectperms = GetCurrentUserProjectPermissions(array_column($projectrows, 'project_id'));
									foreach ($projectrows as $row) {
										$project_id = (int)$row['project_id'];
										if (GetPerm($projectperms, 'viewdata', $project_id) != 1)
											continue;
										$selected = ($projectid == $project_id) ? "selected" : "";
										?>
										<option value="<?=$project_id?>" <?=$selected?>><?=htmlspecialchars($row['project_name'] ?? '', ENT_QUOTES)?> (<?=htmlspecialchars($row['project_costcenter'] ?? '', ENT_QUOTES)?>)</option>
										<?
									}
								?>
							</select>
						</div>
						
						<h4 class="ui dividing blue header">Select Data</h4>
						<div class="ui top attached styled accordion">
							<div class="title" style="padding:5px;">
								<h3 class="ui black header"><i class="dropdown icon"></i>MR&nbsp;<span id="mriIndicator" class="indicator"></span></h3>
							</div>
							<div class="content">
								<div class="ui checkbox">
									<input type="checkbox" name="includeprotocolparms" id="includeprotocolparms" <? if ($a['includeprotocolparms']) { echo "checked"; } ?> value="1" onChange="CheckForMRICriteria()">
									<label>Include protocol parameters</label>
								</div>
								<br>
								<div class="ui checkbox">
									<input type="checkbox" name="includemrqa" id="includemrqa" <? if ($a['includemrqa']) { echo "checked"; } ?> value="1" onChange="CheckForMRICriteria()">
									<label>Include QA</label>
								</div>
								<br>
								<div class="ui checkbox">
									<input type="checkbox" name="groupmrbyvisittype" id="groupmrbyvisittype" <? if ($a['groupmrbyvisittype']) { echo "checked"; } ?> value="1" onChange="CheckForMRICriteria()">
									<label>Separate by study visit type</label>
								</div>
								<br>
								<div class="ui inline field">
									<label>Protocol(s)</label>
									<select name="mr_protocols[]" id="mr_protocols" multiple class="ui search fluid dropdown" onChange="CheckForMRICriteria()">
										<option value="" <? if (!is_null($a) && (in_array("NONE", $a['mr_protocols']) || ($a['mr_protocols'] == ""))) echo "selected"; ?>>Select MRI protocol(s)...
										<option value="ALLPROTOCOLS" <? if (in_array("ALLPROTOCOLS", $a['mr_protocols'])) echo "selected"; ?>>(ALL protocols)
										<?
										/* get unique list of MR protocols from this project */
										/* the selected project only (none selected: no options) */
										$sqlstring = "select a.series_desc from mr_series a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id where c.project_id = ? and a.series_desc <> '' and a.series_desc is not null group by series_desc order by series_desc";
										$result = ABQuery($sqlstring, array((int)$projectid), __LINE__);
										while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
											$seriesdesc = trim($row['series_desc']);
											
											if (in_array($seriesdesc, $a['mr_protocols']))
												$selected = "selected";
											else
												$selected = "";
											?><option value="<?=htmlspecialchars($seriesdesc ?? '', ENT_QUOTES)?>" <?=$selected?>><?=htmlspecialchars($seriesdesc ?? '', ENT_QUOTES)?></option><?
										}
										?>
									</select>
								</div>
							</div>

							<div class="title" style="padding:5px;">
								<h3 class="ui black header"><i class="dropdown icon"></i>EEG&nbsp;<span id="eegIndicator" class="indicator"></span></h3>
							</div>
							<div class="content">
								<div class="ui inline field">
									<label>EEG Protocol</label>
									<select name="eeg_protocols[]" id="eeg_protocols" multiple class="ui search fluid dropdown" onChange="CheckForEEGCriteria()">
										<option value="" <? if (in_array("NONE", $a['eeg_protocols']) || ($a['eeg_protocols'] == "")) echo "selected"; ?>>Select EEG protocol(s)...
										<option value="ALLPROTOCOLS" <? if (in_array("ALLPROTOCOLS", $a['eeg_protocols'])) echo "selected"; ?>>(ALL protocols)
										<?
										/* get unique list of EEG protocols from this project */
										/* the selected project only (none selected: no options) */
										$sqlstring = "select a.series_desc from eeg_series a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id where c.project_id = ? and a.series_desc <> '' and a.series_desc is not null group by series_desc order by series_desc";
											
										$result = ABQuery($sqlstring, array((int)$projectid), __LINE__);
										while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
											$seriesdesc = $row['series_desc'];
											
											if (in_array($seriesdesc, $a['eeg_protocols']))
												$selected = "selected";
											else
												$selected = "";
											?><option value="<?=htmlspecialchars($seriesdesc ?? '', ENT_QUOTES)?>" <?=$selected?>><?=htmlspecialchars($seriesdesc ?? '', ENT_QUOTES)?></option><?
										}
										?>
									</select>
								</div>
							</div>
							
							<div class="title" style="padding:5px;">
								<h3 class="ui black header"><i class="dropdown icon"></i>ET&nbsp;<span id="etIndicator" class="indicator"></span></h3>
							</div>
							<div class="content">
								<div class="ui field">
									<label>ET Protocol</label>
									<select name="et_protocols[]" id="et_protocols" multiple onChange="CheckForETCriteria()" class="ui search dropdown">
										<option value="" <? if (in_array("NONE", $a['et_protocols']) || ($a['et_protocols'] == "")) echo "selected"; ?>>Select ET protocol(s)...
										<option value="ALLPROTOCOLS" <? if (in_array("ALLPROTOCOLS", $a['et_protocols'])) echo "selected"; ?>>(ALL protocols)
										<?
										/* get unique list of ET protocols from this project */
										/* the selected project only (none selected: no options) */
										$sqlstring = "select a.series_desc from et_series a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id where c.project_id = ? and a.series_desc <> '' and a.series_desc is not null group by series_desc order by series_desc";
											
										$result = ABQuery($sqlstring, array((int)$projectid), __LINE__);
										while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
											$seriesdesc = $row['series_desc'];
											
											if (in_array($seriesdesc, $a['et_protocols']))
												$selected = "selected";
											else
												$selected = "";
											?><option value="<?=htmlspecialchars($seriesdesc ?? '', ENT_QUOTES)?>" <?=$selected?>><?=htmlspecialchars($seriesdesc ?? '', ENT_QUOTES)?></option><?
										}
										?>
									</select>
								</div>
							</div>
							
							<div class="title" style="padding:5px;">
								<h3 class="ui black header"><i class="dropdown icon"></i>Pipeline&nbsp;<span id="pipelineIndicator" class="indicator"></span></h3>
							</div>
							<div class="content">
								<div class="ui field">
									Pipeline
									<select class="ui search dropdown" name="pipelineid[]" id="pipelineid" onChange="CheckForPipelineCriteria()" multiple="multiple" style="width: 100%"><?
										/* the selected project only (none selected: no options) */
										$sqlstring2 = "select pipeline_id, pipeline_name from pipelines where pipeline_id in (select a.pipeline_id from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id where c.project_id = ? group by a.pipeline_id) order by pipeline_name";
											
										$result2 = ABQuery($sqlstring2, array((int)$projectid), __LINE__);
										while ($row2 = mysqli_fetch_array($result2, MYSQLI_ASSOC)) {
											$pipelineid = $row2['pipeline_id'];
											$pipelinename = $row2['pipeline_name'];

											$selected = "";
											if (is_array($a['pipelineid']))
												if (in_array($pipelineid, $a['pipelineid']))
													$selected = "selected";
											if (!is_array($a['pipelineid']) && (trim($pipelineid) == trim($a['pipelineid'] ?? '')))
												$selected = "selected";
											?>
											<option value="<?=(int)$pipelineid?>" <?=$selected?>><?=htmlspecialchars($pipelinename ?? '', ENT_QUOTES)?></option>
											<?
										}
									?>
									</select>
								</div>
								<div class="ui field">
									Result name <i class="small blue question circle outline icon" title="For all text fields: Use * as a wildcard. Enclose strings in 'apostrophes' to search for exact match (or to match the * character). Separate multiple names with commas"></i>
									<input type="text" name="pipelineresultname" id="pipelineresultname" value="<?=htmlspecialchars($a['pipelineresultname'] ?? '', ENT_QUOTES)?>" onChange="CheckForPipelineCriteria()">
								</div>
								<div class="ui field">
									Get Datetime from Series. Enter series description <i class="small blue question circle outline icon" title="Try to obtain the date/time of the pipeline result from the series matching this value, instead of the StudyDateTime. Use * as a wildcard. Enclose strings in 'apostrophes' to search for exact match (or to match the * character). Separate multiple names with commas"></i>
									<input type="text" name="pipelineseriesdatetime" id="pipelineseriesdatetime" value="<?=htmlspecialchars($a['pipelineseriesdatetime'] ?? '', ENT_QUOTES)?>" onChange="CheckForPipelineCriteria()" placeholder="Series description...">
								</div>
							</div>
							
							<div class="title" style="padding:5px;">
								<h3 class="ui black header"><i class="dropdown icon"></i>Cognitive and Other Observations&nbsp;<span id="observationIndicator" class="indicator"></span></h3>
							</div>
							<div class="content">
								<div class="ui field">
									Observation name(s)
									<select class="ui search dropdown" name="observationname[]" id="observationname" onChange="CheckForObservationCriteria()" multiple="multiple" style="width: 100%"><?
										/* the selected project only (none selected: no options) */
										$sqlstringA = "SELECT distinct(a.observation_name) from observations a left join enrollment b on a.enrollment_id = b.enrollment_id where b.project_id = ? order by a.observation_name";
											
										$resultA = ABQuery($sqlstringA, array((int)$projectid), __LINE__);
										while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {
											$observationname = $rowA['observation_name'];
											if (trim($observationname) != "") {
												$selected = "";
												if (is_array($a['observationname']))
													if (in_array($observationname, $a['observationname']))
														$selected = "selected";
												if (!is_array($a['observationname']) && (trim($observationname) == trim($a['observationname'] ?? '')))
													$selected = "selected";
												?><option value="<?=htmlspecialchars($observationname ?? '', ENT_QUOTES)?>" <?=$selected?>><?=htmlspecialchars($observationname ?? '', ENT_QUOTES)?></option><?
											}
										}
									?>
									</select>
								</div>
								<div class="ui checkbox">
									<input type="checkbox" name="includeallobservations" id="includeallobservations" value="1" <? if ($a['includeallobservations']) echo "checked"; ?> onChange="CheckForObservationCriteria()">
									<label>Include all observations</label>
								</div>
							</div>
							
							<div class="title" style="padding:5px;">
								<h3 class="ui black header"><i class="dropdown icon"></i>Interventions/Dosing&nbsp;<span id="interventionIndicator" class="indicator"></span></h3>
							</div>
							<div class="content">
								<div class="ui field">
									<label>Intervention variable name(s) <i class="small blue question circle outline icon" title="Find all of the following interventions and display the 'value'. Depending on where the data was imported from, 'value' may likely be blank"></i></label>
									<select class="ui search dropdown" name="interventionname[]" id="interventionname" onChange="CheckForInterventionCriteria()" multiple="multiple" style="width: 100%">
									<?
										/* the selected project only (none selected: no options) */
										$sqlstringA = "SELECT distinct(a.intervention_name) FROM interventions a left join enrollment b on a.enrollment_id = b.enrollment_id where b.project_id = ? order by a.intervention_name";
											
										$resultA = ABQuery($sqlstringA, array((int)$projectid), __LINE__);
										while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {
											$interventionname = $rowA['intervention_name'];
											$selected = "";
											if (is_array($a['interventionname']))
												if (in_array($interventionname, $a['interventionname']))
													$selected = "selected";
											if (!is_array($a['interventionname']) && (trim($interventionname) == trim($a['interventionname'] ?? '')))
												$selected = "selected";
											?><option value="<?=htmlspecialchars($interventionname ?? '', ENT_QUOTES)?>" <?=$selected?>><?=htmlspecialchars($interventionname ?? '', ENT_QUOTES)?></option><?
										}
									?>
									</select>
								</div>
								<div class="ui checkbox">
									<input type="checkbox" name="includeallinterventions" id="includeallinterventions" value="1" <? if ($a['includeallinterventions']) echo "checked"; ?>>
									<label>Include all intervention/dosing variables</label>
								</div>
								<br>
								<div class="ui checkbox">
									<input type="checkbox" name="includeinterventiondetails" id="includeinterventiondetails" value="1" <? if ($a['includeinterventiondetails']) echo "checked"; ?>>
									<label>Include intervention/dose extended details</label>
								</div>
								<div class="ui styled segment">
									<div class="ui checkbox">
										<input type="checkbox" name="includetimesincedose" id="includetimesincedose" value="1" <? if ($a['includetimesincedose']) echo "checked"; ?> onChange="CheckForInterventionCriteria()">
										<label>Include <b>time since dose</b> <i class="small blue question circle outline icon" title="Includes this dose as the first dose of the specified time period, and calculates 'time since dose' for all other events that happen within the specified timeframe"></i></label>
									</div>

									<div class="ui field">
										<label>Dose variable(s)</label>
										<select class="ui search dropdown" name="dosevariable[]" id="dosevariable" onChange="CheckForInterventionCriteria()" multiple="multiple">
										<?
											/* the selected project only (none selected: no options) */
											$sqlstringA = "SELECT distinct(a.intervention_name) FROM interventions a left join enrollment b on a.enrollment_id = b.enrollment_id where b.project_id = ? order by a.intervention_name";
											$resultA = ABQuery($sqlstringA, array((int)$projectid), __LINE__);
											while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {
												$interventionname = $rowA['intervention_name'];
												$selected = "";
												if (is_array($a['dosevariable']))
													if (in_array($interventionname, $a['dosevariable']))
														$selected = "selected";
												if (!is_array($a['dosevariable']) && (trim($interventionname) == trim($a['dosevariable'] ?? '')))
													$selected = "selected";
												?><option value="<?=htmlspecialchars($interventionname ?? '', ENT_QUOTES)?>" <?=$selected?>><?=htmlspecialchars($interventionname ?? '', ENT_QUOTES)?></option><?
											}
										?>
										</select>
									</div>

									<div class="ui field">
										<label>Group dose time by</label>
										<select name="dosetimerange" id="dosetimerange" onChange="CheckForInterventionCriteria()" class="ui dropdown">
											<!--<option value="hour">Hour-->
											<option value="day" selected>Day
											<!--<option value="week">Week
											<option value="month">Month
											<option value="year">Year-->
										</select>
									</div>

									<div class="ui field">
										<label>Display time since dose in</label>
										<select name="dosedisplaytime" id="dosedisplaytime" onChange="CheckForInterventionCriteria()" class="ui dropdown">
											<option value="sec" <? if ($a['dosedisplaytime'] == "sec") echo "selected"; ?> >Seconds
											<option value="min" <? if ( ($a['dosedisplaytime'] == "min") || ($a['dosedisplaytime'] == "")) echo "selected"; ?> >Minutes
											<option value="hour" <? if ($a['dosedisplaytime'] == "hour") echo "selected"; ?> >Hours
										</select>
									</div>
								</div>
								
							</div>
						</div>

						<h4 class="ui dividing blue header">Timeline Correlation</h4>
						<div class="ui field">
							<label>Pinned variable <i class="small blue question circle outline icon" title="From the selected variables above, this is the variable from which distance-in-time to all other selected variables will be calculated"></i></label>
							<input name="pinnedvariable" value="<?=htmlspecialchars($a['pinnedvariable'] ?? '', ENT_QUOTES)?>">
						</div>
						<div class="ui field">
							<label>Distance variable <i class="small blue question circle outline icon" title="From the selected variables above, this is the variable to which distance-in-time from the pinned variable will be calculated"></i></label>
							<input name="distancevariable" value="<?=htmlspecialchars($a['distancevariable'] ?? '', ENT_QUOTES)?>">
						</div>
						
						<h4 class="ui dividing blue header">Grouping Options</h4>
						<div class="ui checkbox">
							<input type="checkbox" name="groupbydate" value="1" <? if ($a['groupbydate']) echo "checked"; ?>>
							<label>Group by event DATE <i class="small blue question circle outline icon" title="Group output rows by UID, then <i>date</i> [<?=date('Y-m-d')?>], not date<u>time</u> [<?=date('Y-m-d H:i:s')?>]."></i></label>
						</div>
						<div class="ui inline fields">
							<div class="ui checkbox">
								<input type="checkbox" name="collapsevariables" value="1" <? if ($a['collapsevariables']) echo "checked"; ?>>
								<label>Collapse variables <i class="small blue question circle outline icon" title="Expression to match a grouping, <i>by day</i>. For example, to collapse <tt>var1_xyz</tt>, <tt>var1_abc</tt>, <tt>var1_a</tt>, into 1 row and 3 columns, use <code style='color: #000'>var#_*</code>. <tt>#</tt> represents any integer number, and <tt>*</tt> represents any string."></i></label>
							</div>
							<input type="text" name="collapsebyexpression" value="<?=htmlspecialchars($a['collapsebyexpression'] ?? '', ENT_QUOTES)?>" placeholder="Collapse by expression...">
						</div>

						<h4 class="ui dividing blue header">Output Options</h4>
						<div class="ui checkbox">
							<input type="checkbox" name="includeemptysubjects" value="1" <? if ($a['includeemptysubjects']) echo "checked"; ?>>
							<label>Include subjects without data <i class="small blue question circle outline icon" title="Includes subjects which are part of this project, but have none of the selected data"></i></label>
						</div>
						<br>
						<div class="ui field">
							<label>Blank value string <i class="small blue question circle outline icon" title="If a value exists, but the value is blank, display this string instead"></i></label>
							<input name="blankvalueplaceholder" value="<?=htmlspecialchars($a['blankvalueplaceholder'] ?? '', ENT_QUOTES)?>" required>
						</div>
						<div class="ui field">
							<label>Missing value string <i class="small blue question circle outline icon" title="If a value is missing, display this string instead"></i></label>
							<input name="missingvalueplaceholder" value="<?=htmlspecialchars($a['missingvalueplaceholder'] ?? '', ENT_QUOTES)?>" placeholder="Missing value placeholder...">
						</div>
						<div class="ui checkbox">
							<input type="checkbox" name="includeduration" value="1" <? if ($a['includeduration']) echo "checked"; ?>>
							<label>Include event duration <i class="small blue question circle outline icon" title="If an event has a start and stop time, include the duration in the output"></i></label>
						</div>
						<br>
						<div class="ui checkbox">
							<input type="checkbox" name="includeenddate" value="1" <? if ($a['includeenddate']) echo "checked"; ?>>
							<label>Include end datetime <i class="small blue question circle outline icon" title="If an event has a end date, include the end date in the output"></i></label>
						</div>
						<br>
						<div class="ui checkbox">
							<input type="checkbox" name="includeheightweight" value="1" <? if ($a['includeheightweight']) echo "checked"; ?>>
							<label>Include subject heigh/weight <i class="small blue question circle outline icon" title="Include the subject's height and weight in the output"></i></label>
						</div>
						<br>
						<table>
							<tr>
								<td width="50%">
									Reporting format<br>
									<div class="ui radio checkbox">
										<input type="radio" name="reportformat" value="long" <? if (($a['reportformat'] == "long") || ($a['reportformat'] == "")) echo "checked"; ?>>
										<label>Long</label>
									</div>
									<!--<input type="radio" name="reportformat" value="wide" <? if ($a['reportformat'] == "wide") echo "checked"; ?>>Wide-->
								</td>
								<td style="padding-left: 20px">
									Output format<br>
									<div class="ui radio checkbox">
										<input type="radio" name="outputformat" value="table" <? if (($a['outputformat'] == "table") || ($a['outputformat'] == "")) echo "checked"; ?>>
										<label>Table (screen)</label>
									</div>
									<br>
									<div class="ui radio checkbox">
										<input type="radio" name="outputformat" value="csv" <? if ($a['outputformat'] == "csv") echo "checked"; ?>>
										<label>.csv</label>
									</div>
								</td>
							</tr>
						</table>
						<br>
						<button class="ui fluid primary button" onClick="document.analysisbuilder.action.value='viewanalysissummary'; return;"><i class="search icon"></i>Update Summary</button>
						<br><br>
						<div class="ui fluid action input">
							<input type="text" name="savedsearchname" placeholder="Saved search name..." value="<?=htmlspecialchars($a['savedsearchname'] ?? '', ENT_QUOTES)?>">
							<button class="ui basic compact button" onClick="document.analysisbuilder.action.value='savesearch'; return;"><i class="save icon"></i> Save search</button>
						</div>
						</form>
					</div>
				</div>
				
				<!-- ************** right side results table ************** -->
				<div class="ui twelve wide column" style="overflow: auto; padding:0px" id="resultsTable">
					<?
						if ($a['reportformat'] == "long") {
							if ($a['pinnedvariable'] == "") {
								list($h, $t, $n) = CreateLongReport($projectid, $a);
							}
							else {
								list($h, $t, $n) = TimelineCorrelationReport($projectid, $a);
							}
						}
						
						//PrintVariable($t);
						
						if ($a['outputformat'] == "table") {
							?>
							<div class="ui accordion">
								<div class="title">
									<i class="dropdown icon"></i>Debug notes
								</div>
								<div class="content">
									<pre class="tt" style="font-size: smaller"><?=htmlspecialchars($n ?? '', ENT_QUOTES)?></pre>
								</div>
							</div>
							<?
							PrintTable($h, $t, $a);
						}
						elseif ($a['outputformat'] == "csv") {
							PrintCSV($h, $t, $a);
						}
					?>
				</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- CreateLongReport ------------------- */
	/* -------------------------------------------- */
	function CreateLongReport($projectid, $a) {

		/* setup some global-ish variables */
		$doseVariable = $a['dosevariable'];
		$doseTimeRange = $a['dosetimerange'];
		$doseDisplayTime = $a['dosedisplaytime'];
		$includeDuration = $a['includeduration'];
		$includeEndDate = $a['includeenddate'];
		$includeHeightWeight = $a['includeheightweight'];
		$blankValuePlaceholder = $a['blankvalueplaceholder'];
		$missingValuePlaceholder = $a['missingvalueplaceholder'];
		$groupByDate = $a['groupbydate'];
		$collapseByVars = $a['collapsevariables'];
		$collapseExpression = $a['collapsebyexpression'];
		$pinnedvariable = trim($a['pinnedvariable']);
		$distancevariable = trim($a['distancevariable']);
		
		/* create the table */
		$t;
		
		if ($projectid == 0) {
			Error("Project is blank. Select a project to generate a report");
			return;
		}
		
		/* get all of the subject information */
		$sqlstring = "select a.*, b.* from subjects a left join enrollment b on a.subject_id = b.subject_id where b.project_id = ? order by a.uid";
		$result = ABQuery($sqlstring, array((int)$projectid), __LINE__);
		$i = 0;
		while ($rowA = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$subjects[$i]['subjectid'] = $rowA['subject_id'];
			$subjects[$i]['uid'] = $rowA['uid'];
			$subjects[$i]['enrollmentid'] = $rowA['enrollment_id'];
			$subjects[$i]['dob'] = $rowA['birthdate'];
			$subjects[$i]['sex'] = $rowA['gender'];
			$subjects[$i]['height'] = $rowA['height'];
			$subjects[$i]['weight'] = $rowA['weight'];
			$subjects[$i]['enrollgroup'] = $rowA['enroll_subgroup'];
			
			$altuids = GetAlternateUIDs($subjects[$i]['subjectid'], $subjects[$i]['enrollmentid']);
			$subjects[$i]['altuids'] = implode2(" | ", $altuids);
			
			$i++;
		}
		
		/* loop through the subjects and add their info to the table */
		$row = 0;
		foreach ($subjects as $i => $subj) {
			$hasdata = false;
			
			$uid = $subj['uid'];
			if ($groupByDate)
				$row = $uid . "0000-00-00";
			else
				$row = $uid . "0000-00-00 00:00:00";
				
			$enrollmentid = $subj['enrollmentid'];
			$age = "";
			
			/* get dose datetimes for this enrollment */
			$interventiondoses = array();
			if ($a['includetimesincedose']) {
				$paramsA = array((int)$enrollmentid);
				$dosestr = CreateSQLSearchString("intervention_name", $doseVariable, $paramsA);
				/* skip when no dose variable was selected */
				if ($dosestr != "") {
					$sqlstringA = "select * from interventions where enrollment_id = ? and ($dosestr)";
					$resultA = ABQuery($sqlstringA, $paramsA, __LINE__);
					$i=0;
					while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {
						/* add the observation info to this row */
						$interventiondoses[$i]['date'] = $rowA['startdate'];
						$interventiondoses[$i]['doseamount'] = $rowA['doseamount'];
						$interventiondoses[$i]['dosekey'] = $rowA['dosekey'];
						$i++;
					}
				}
			}
			
			/* ---------- get all of the MR protocol info ---------- */
			if (!empty($a['mr_protocols'])) {
				
				$paramsA = array((int)$enrollmentid);
				if (in_array("ALLPROTOCOLS", $a['mr_protocols'])) {
					$sqlstringA = "select a.*, b.* from mr_series a left join studies b on a.study_id = b.study_id where b.enrollment_id = ?";
				}
				else {
					foreach ($a['mr_protocols'] as $mrprotocol)
						$paramsA[] = trim($mrprotocol);
					$mrprotocollist = implode(",", array_fill(0, count($a['mr_protocols']), "?"));
					$sqlstringA = "select a.*, b.* from mr_series a left join studies b on a.study_id = b.study_id where b.enrollment_id = ? and a.series_desc in ($mrprotocollist)";
					//$sqlstringA = "select a.*, b.*, count(a.series_desc) 'seriescount' from mr_series a left join studies b on a.study_id = b.study_id where b.enrollment_id = $enrollmentid and a.series_desc in ($mrprotocollist) group by a.series_desc";
				}
			
				/* add in the protocols */
				$resultA = ABQuery($sqlstringA, $paramsA, __LINE__);
				while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {
					$seriesdesc = preg_replace('/\s+/', '', $rowA['series_desc']);
					$seriesid = $rowA['mrseries_id'];
					$seriesdatetime = $rowA['series_datetime'];
					$pixdimX = $rowA['series_spacingx'];
					$pixdimY = $rowA['series_spacingy'];
					$pixdimZ = $rowA['series_spacingz'];
					$dimX = $rowA['dimX'];
					$dimY = $rowA['dimY'];
					$dimZ = $rowA['dimZ'];
					$dimT = $rowA['dimT'];
					$tr = $rowA['series_tr'];
					$te = $rowA['series_te'];
					$ti = $rowA['series_ti'];
					$flip = $rowA['series_flip'];
					$seriesnum = $rowA['series_num'];
					$studynum = $rowA['study_num'];
					$numseries = $rowA['seriescount'];
					$studyheight = $rowA['study_height'];
					$studyweight = $rowA['study_weight'];
					$studydatetime = $rowA['study_datetime'];
					$studyage = $rowA['study_ageatscan'];
					$studynotes = $rowA['study_notes'];
					$studyvisit = $rowA['study_type'];
					
					list($studyAge, $calcStudyAge) = GetStudyAge($subj['dob'], $studyage, $studydatetime);
					
					if ($studyAge == null)
						$studyAge = "-";
					else
						$studyAge = number_format($studyAge,1);

					if ($calcStudyAge == null)
						$calcStudyAge = "-";
					else
						$calcStudyAge = number_format($calcStudyAge,1);
					
					if (($studyheight == "") || ($studyheight == "null") || ($studyheight == 0))
						$height = $subj['height'];
					else
						$height = $studyheight;
					
					if (($studyweight == "") || ($studyweight == "null") || ($studyweight == 0))
						$weight = $subj['weight'];
					else
						$weight = $studyweight;
						
					if ($a['groupmrbyvisittype'])
						$seriesdesc = "$seriesdesc" . "_$studyvisit";
					
					/* need to add the demographic info to every row */
					if ($groupByDate)
						$row = $uid . substr($studydatetime, 0, 10);
					else
						$row = "$uid$studydatetime";
						
					$t[$row]['UID'] = $subj['uid'];
					$t[$row]['Sex'] = $subj['sex'];
					$t[$row]['AgeAtEvent'] = $studyAge;
					$t[$row]['CalcAgeAtEvent'] = $calcStudyAge;
					if ($includeHeightWeight) {
						$t[$row]['Height'] = $height;
						$t[$row]['Weight'] = $weight;
					}
					$t[$row]['EnrollGroup'] = $subj['enrollgroup'];
					$t[$row]['AltUIDs'] = $subj['altuids'];
					$t[$row]['VisitType'] = $studyvisit;
					
					/* add the protocol info to the row */
					$t[$row]["$seriesdesc-SeriesNum"] = $seriesnum;
					$t[$row]["$seriesdesc-StudyDateTime"] = $studydatetime;
					$t[$row]['EventDateTime'] = $seriesdatetime;
					$t[$row]["$seriesdesc-StudyID"] = $subj['uid'] . $studynum;
					//$t[$row]["$seriesdesc-NumSeries"] = $numseries;
					//$t[$row]["$seriesdesc-Notes"] = $studynotes;
					
					list($timeSinceDose, $doseamount, $dosekey) = GetTimeSinceDose($doses, $seriesdatetime, $doseDisplayTime);
					if ($timeSinceDose != null) {
						$t[$row]["$seriesdesc-TIMESINCEDOSE-$doseDisplayTime"] = $timeSinceDose;
						$t[$row]['DoseAmount'] = $doseamount;
						$t[$row]['DoseKey'] = $dosekey;
					}
					else {
						$n .= $subj['uid'] . ": $seriesdesc-TIMESINCEDOSE-$doseDisplayTime was null. Comparing DOSE TIMES " . json_encode($doses) . " to ITEM TIME $seriesdatetime\n";
					}
					
					if ($a["includeprotocolparms"]) {
						$t[$row]["$seriesdesc-voxX"] = $pixdimX;
						$t[$row]["$seriesdesc-voxY"] = $pixdimY;
						$t[$row]["$seriesdesc-voxZ"] = $pixdimZ;
						$t[$row]["$seriesdesc-dimX"] = $dimX;
						$t[$row]["$seriesdesc-dimY"] = $dimY;
						$t[$row]["$seriesdesc-dimZ"] = $dimZ;
						$t[$row]["$seriesdesc-dimT"] = $dimT;
						$t[$row]["$seriesdesc-TR"] = $tr;
						$t[$row]["$seriesdesc-TE"] = $te;
						$t[$row]["$seriesdesc-TI"] = $ti;
						$t[$row]["$seriesdesc-flip"] = $flip;
					}
					
					if ($a['includemrqa']) {
						$resultC = ABQuery("select * from mr_qa where mrseries_id = ?", array((int)$seriesid), __LINE__);
						$rowC = mysqli_fetch_array($resultC, MYSQLI_ASSOC);
						
						$t[$row]["$seriesdesc-io_snr"] = $rowC['io_snr'];
						$t[$row]["$seriesdesc-pv_snr"] = $rowC['pv_snr'];
						$t[$row]["$seriesdesc-move_minx"] = $rowC['move_minx'];
						$t[$row]["$seriesdesc-move_miny"] = $rowC['move_miny'];
						$t[$row]["$seriesdesc-move_minz"] = $rowC['move_minz'];
						$t[$row]["$seriesdesc-move_maxx"] = $rowC['move_maxx'];
						$t[$row]["$seriesdesc-move_maxy"] = $rowC['move_maxy'];
						$t[$row]["$seriesdesc-move_maxz"] = $rowC['move_maxz'];
						$t[$row]["$seriesdesc-acc_minx"] = $rowC['acc_minx'];
						$t[$row]["$seriesdesc-acc_miny"] = $rowC['acc_miny'];
						$t[$row]["$seriesdesc-acc_minz"] = $rowC['acc_minz'];
						$t[$row]["$seriesdesc-acc_maxx"] = $rowC['acc_maxx'];
						$t[$row]["$seriesdesc-acc_maxy"] = $rowC['acc_maxy'];
						$t[$row]["$seriesdesc-acc_maxz"] = $rowC['acc_maxz'];
						$t[$row]["$seriesdesc-rot_minp"] = $rowC['rot_minp'];
						$t[$row]["$seriesdesc-rot_minr"] = $rowC['rot_minr'];
						$t[$row]["$seriesdesc-rot_miny"] = $rowC['rot_miny'];
						$t[$row]["$seriesdesc-rot_maxp"] = $rowC['rot_maxp'];
						$t[$row]["$seriesdesc-rot_maxr"] = $rowC['rot_maxr'];
						$t[$row]["$seriesdesc-rot_maxy"] = $rowC['rot_maxy'];
					}
					
					$hasdata = true;
				}
			}

			/* ---------- Observations ---------- */
			if (($a['includeallobservations']) || ($a['observationname'] != "")) {
				$paramsA = array((int)$enrollmentid);
				if ($a['includeallobservations']) {
					$sqlstringA = "select * from observations where enrollment_id = ?";
				}
				else {
					$sqlstringA = "select * from observations where enrollment_id = ? and (" . CreateSQLSearchString("observation_name", $a['observationname'], $paramsA) . ")";
				}
				$resultA = ABQuery($sqlstringA, $paramsA, __LINE__);
				while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {

					$observationname = $rowA['observation_name'];
					
					/* attempt to collapse variables based on the expression provided by the user */
					$timepoint = "";
					if ($collapseByVars)
						if ($collapseExpression != "") {
							/* replace all potential regex characters that the user may have entered */
							$preg = preg_quote2($collapseExpression);
							//$n .= "CollapseBy expression after preg_replace2(observations): [$preg]\n";
							
							/* replace the escaped # and * with the equivalent actual regex chars */
							$preg = str_replace("*", "+", $preg);
							$preg = "/^" . str_replace("#", "(\d+)", $preg) . "/";
							$n .= "Final collapseBy expression (observations): [$preg]\n";
							preg_match($preg, $observationname, $matches);
							$timepoint = $matches[1];
							$observationname = str_replace($timepoint, "", $observationname);
						}
						else
							$n .= "Collapse variables was selected, but an expression was not specified\n";

					if ($groupByDate || $collapseByVars)
						$row = $uid . substr($rowA['observation_startdate'], 0, 10) . $timepoint;
					else
						$row = $uid . $rowA['observation_startdate'];
					
					if ($collapseByVars)
						$t[$row]['collapseGroup'] = $timepoint;
					
					$observationvalue = $rowA['observation_value'];
					
					$age = AgeOnDate($subj['dob'], $rowA['observation_startdate']);
					
					/* need to add the demographic info to every row */
					$t[$row]['UID'] = $subj['uid'];
					$t[$row]['Sex'] = $subj['sex'];
					if ($includeHeightWeight) {
						$t[$row]['Height'] = $subj['height'];
						$t[$row]['Weight'] = $subj['weight'];
					}
					$t[$row]['AgeAtEvent'] = $age;
					$t[$row]['EnrollGroup'] = $subj['enrollgroup'];
					$t[$row]['AltUIDs'] = $subj['altuids'];

					/* add the observation info to this row */
					$t[$row]['EventDateTime'] = $rowA['observation_startdate'];
					if ($includeDuration)
						$t[$row][$observationname . '_DURATION'] = $rowA['observation_duration'];
					if ($includeEndDate)
						$t[$row][$observationname . '_ENDDATETIME'] = $rowA['observation_enddate'];
					if ($observationvalue == "")
						$t[$row][$observationname] = $blankValuePlaceholder;
					else
						$t[$row][$observationname] = $observationvalue;

					list($timeSinceDose, $doseamount, $dosekey) = GetTimeSinceDose($doses, $rowA['observation_startdate'], $doseDisplayTime);
					if ($timeSinceDose != null) {
						$t[$row]["$observationname-TimeSinceDose-$doseDisplayTime"] = $timeSinceDose;
						$t[$row]['DoseAmount'] = $doseamount;
						$t[$row]['DoseKey'] = $dosekey;
					}
					else {
						$n .= $subj['uid'] . ": $observationname-TimeSinceDose-$doseDisplayTime was null. Comparing DOSE TIMES " . json_encode($doses) . " to ITEM TIME " . $rowA['observation_startdate'] . "\n";
					}

					$hasdata = true;
				}
			}
			
			/* ---------- Interventions ---------- */
			if (($a['includeallinterventions']) || ($a['interventionname'] != "") || ($a['includeinterventiondetails']) || ($a['dosevariable'] != "")) {
				
				$paramsA = array((int)$enrollmentid);
				$interventionarray = array();
				if ($a['includeallinterventions']) {
					$sqlstringA = "select * from interventions where enrollment_id = ?";
				}
				else {
					
					if (is_array($a['interventionname']))
						$interventionarray = array_merge($interventionarray, $a['interventionname']);
					elseif (($a['interventionname'] != "") && ($a['interventionname'] != null))
						$interventionarray[] = $a['interventionname'];
						
					$interventionarray = array_unique(array_filter(array_map('trim', $interventionarray), 'strlen'));

					$interventionstr = CreateSQLSearchString("intervention_name", $interventionarray, $paramsA);
					if ($interventionstr == "") {
						$sqlstringA = "select * from interventions where enrollment_id = ?";
					}
					else {
						$sqlstringA = "select * from interventions where enrollment_id = ? and ($interventionstr)";
					}
				}
				if (($a['includeallinterventions']) || (count($interventionarray) > 0)) {
					$resultA = ABQuery($sqlstringA, $paramsA, __LINE__);
					while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {

						$interventionname = $rowA['intervention_name'];

						/* attempt to collapse variables based on the expression provided by the user */
						$timepoint = "";
						if ($collapseByVars)
							if ($collapseExpression != "") {
								/* replace all potential regex characters that the user may have entered */
								$preg = preg_quote2($collapseExpression);
								//$n .= "CollapseBy expression after preg_replace2(interventions): [$preg]\n";
								
								/* replace the escaped # and * with the equivalent actual regex chars */
								$preg = str_replace("*", "+", $preg);
								$preg = "/^" . str_replace("#", "(\d+)", $preg) . "/";
								$n .= "Final collapseBy expression (interventions): [$preg]\n";
								preg_match($preg, $interventionname, $matches);
								$timepoint = $matches[1];
								$interventionname = str_replace($timepoint, "", $interventionname);
							}
							else
								$n .= "Collapse variables was selected, but an expression was not specified\n";

						if ($groupByDate || $collapseByVars)
							$row = $uid . substr($rowA['startdate'], 0, 10) . $timepoint;
						else
							$row = $uid . $rowA['startdate'];
						
						if ($collapseByVars)
							$t[$row]['collapseGroup'] = $timepoint;

						$interventionvalue = $rowA['intervention_value'];
						
						$age = AgeOnDate($subj['dob'], $rowA['startdate']);
						
						/* need to add the demographic info to every row */
						$t[$row]['UID'] = $subj['uid'];
						$t[$row]['Sex'] = $subj['sex'];
						if ($includeHeightWeight) {
							$t[$row]['Height'] = $subj['height'];
							$t[$row]['Weight'] = $subj['weight'];
						}
						$t[$row]['AgeAtEvent'] = $age;
						$t[$row]['EnrollGroup'] = $subj['enrollgroup'];
						$t[$row]['AltUIDs'] = $subj['altuids'];

						/* add the intervention info to this row */
						$t[$row]['EventDateTime'] = $rowA['startdate'];
						if ($includeDuration)
							$t[$row][$interventionname . '_DURATION'] = $rowA['duration'];
						if ($includeEndDate)
							$t[$row][$interventionname . '_ENDDATETIME'] = $rowA['enddate'];
						if ($interventionvalue == "")
							$t[$row][$interventionname] = $blankValuePlaceholder;
						else
							$t[$row][$interventionname] = $interventionvalue;

						list($timeSinceDose, $doseamount, $dosekey) = GetTimeSinceDose($doses, $rowA['startdate'], $doseDisplayTime);
						if ($timeSinceDose != null) {
							$t[$row]["$interventionname-TimeSinceDose-$doseDisplayTime"] = $timeSinceDose;
							$t[$row]['DoseAmount'] = $doseamount;
							$t[$row]['DoseKey'] = $dosekey;
						}
						else {
							$n .= $subj['uid'] . ": $interventionname-TimeSinceDose-$doseDisplayTime was null. Comparing DOSE TIMES " . json_encode($doses) . " to ITEM TIME " . $rowA['startdate'] . "\n";
						}

						/* add the intervention details */
						if ($a['includeinterventiondetails']) {
							$t[$row][$interventionname . '_doseamount'] = $rowA['doseamount'];
							$t[$row][$interventionname . '_dosekey'] = $rowA['dosekey'];
						}
						
						$hasdata = true;
					}
				}
			}
			
			/* ----- Pipeline ----- */
			if (($a['pipelineresultname'] != "") && ($a['pipelineid'] != "NONE")) {
				/* get the pipeline result names first (due to MySQL bug which prevents joining in this table in the main query) */
				$resultnameids = array();
				$paramsX = array();
				$sqlstringX = "select * from analysis_resultnames where " . CreateSQLSearchString("result_name", $a['pipelineresultname'], $paramsX);
				$resultX = ABQuery($sqlstringX, $paramsX, __LINE__);
				while ($rowX = mysqli_fetch_array($resultX, MYSQLI_ASSOC)) {
					$resultnameids[] = $rowX['resultname_id'];
					$resultnames[$rowX['resultname_id']] = $rowX['result_name'];
				}

				if (count($resultnameids) > 0) {
					$paramsA = array((int)$projectid);
					$sqlstringA = "SELECT c.study_datetime, c.study_height, c.study_weight, c.study_type, c.study_id, c.study_num, c.study_modality, e.birthdate, TIMESTAMPDIFF( MONTH, e.birthdate, c.study_datetime ) 'ageinmonths', b.* FROM analysis a LEFT JOIN analysis_results b ON a.analysis_id = b.analysis_id LEFT JOIN studies c ON a.study_id = c.study_id LEFT JOIN enrollment d on c.enrollment_id = d.enrollment_id LEFT JOIN subjects e ON d.subject_id = e.subject_id WHERE e.isactive = 1 AND d.project_id = ? AND (" . CreateSQLSearchString("a.pipeline_id", $a['pipelineid'], $paramsA) . ") AND b.result_nameid IN(" . implode(",", array_fill(0, count($resultnameids), "?")) . ") AND b.result_type = 'v' AND e.subject_id = ? ORDER BY c.study_num, c.study_datetime";
					$paramsA = array_merge($paramsA, $resultnameids, array((int)$subj['subjectid']));
					
					$laststudyid = "";
					
					/* create a hash of series datetimes */
					$resultA = ABQuery($sqlstringA, $paramsA, __LINE__);
					if (mysqli_num_rows($resultA) > 0) {
						while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {
							$studyage = $rowA['ageinmonths']/12.0;
							$studydatetime = $rowA['study_datetime'];
							$studyheight = $rowA['study_height'];
							$studyweight = $rowA['study_weight'];
							$studynum = $rowA['study_num'];
							$studyid = $rowA['study_id'];
							$studyvisit = $rowA['study_type'];
							$studymodality = strtolower($rowA['study_modality']);
							
							if (($studyage == "") || ($studyage == "null") || ($studyage == 0)) $age = strtotime($studydate) - strtotime($subj['dob']);
							else $age = $studyage;
							
							if (($studyheight == "") || ($studyheight == "null") || ($studyheight == 0)) $height = $subj['height'];
							else $height = $studyheight;
							
							if (($studyweight == "") || ($studyweight == "null") || ($studyweight == 0)) $weight = $subj['weight'];
							else $weight = $studyweight;
							
							/* if we should search for a series datetime */
							$variabledatetime = $studydatetime;
							if ($a['pipelineseriesdatetime'] != "") {
								$resultB = null;
								$seriestable = GetSeriesTableName($studymodality);
								if ($seriestable != "") {
									$paramsB = array();
									$sqlstringB = "select series_datetime from `$seriestable` where (" . CreateSQLSearchString("series_protocol", $a['pipelineseriesdatetime'], $paramsB) . ") and study_id = ? limit 1";
									$paramsB[] = (int)$studyid;
									$resultB = ABQuery($sqlstringB, $paramsB, __LINE__);
								}
								if ($resultB && (mysqli_num_rows($resultB) > 0)) {
									$rowB = mysqli_fetch_array($resultB, MYSQLI_ASSOC);
									$variabledatetime = $rowB['series_datetime'];

									if ($groupByDate)
										$row = $uid . substr($rowA['startdate'], 0, 10);
									else
										$row = $uid . $rowA['startdate'];
									
									//$t[$row]['SeriesDateTime'] = $variabledatetime;
								}
							}
							if ($groupByDate)
								$row = $uid . substr($variabledatetime, 0, 10);
							else
								$row = $uid . $variabledatetime;
							
							/* need to add the demographic info to every row */
							$t[$row]['UID'] = $subj['uid'];
							$t[$row]['Sex'] = $subj['sex'];
							$t[$row]['AgeAtEvent'] = $age;
							if ($includeHeightWeight) {
								$t[$row]['Height'] = $height;
								$t[$row]['Weight'] = $weight;
							}
							$t[$row]['EnrollGroup'] = $subj['enrollgroup'];
							$t[$row]['AltUIDs'] = $subj['altuids'];
							$t[$row]['Pipeline-StudyID'] = $subj['uid'] . $studynum;
							$t[$row]['Pipeline-StudyDateTime'] = $studydatetime;
							$t[$row]['EventDateTime'] = $variabledatetime;
							$t[$row]['VisitType'] = $studyvisit;

							$resultname = trim($resultnames[$rowA['result_nameid']]);
							
							/* add the observation info to this row */
							$t[$row][$resultname] = $rowA['result_value'];

							list($timeSinceDose, $doseamount, $dosekey) = GetTimeSinceDose($doses, $variabledatetime, $doseDisplayTime);
							if ($timeSinceDose != null) {
								$t[$row][$resultname . "_TIMESINCEDOSE_$doseDisplayTime"] = $timeSinceDose;
								$t[$row]['DoseAmount'] = $doseamount;
								$t[$row]['DoseKey'] = $dosekey;
							}
							
							$hasdata = true;
							$laststudyid = $studyid;
						}
						$row++;
					}
				}
				else {
					$n .= "Pipeline results not found using search criteria entered. Check the analysis result name and try again. SQL [$sqlstringX]\n";
				}
			}
			
			/* ----- add a row if the subject had no data ----- */
			if ((!$hasdata) && ($a['includeemptysubjects'] == 1)) {
				$t[$row]['UID'] = $subj['uid'];
				$t[$row]['Sex'] = $subj['sex'];
				if ($includeHeightWeight) {
					$t[$row]['Height'] = $subj['height'];
					$t[$row]['Weight'] = $subj['weight'];
				}
				$t[$row]['EnrollGroup'] = $subj['enrollgroup'];
				$t[$row]['AltUIDs'] = $subj['altuids'];
				$t[$row]['AgeAtEvent'] = $age;
			}
		}

		/* create table header */
		$h2 = array();
		foreach ($t as $r => $subj) {
			foreach ($subj as $col => $vals) {
				$h2[$col] = "";
			}
		}
		$h = array_keys($h2);

		/* calculate nearest-in-time for the distance variable based on pinned variable */
		if ($pinnedvariable != "") {
			$pinnedLookupTable = array();

			/* loop through the rows, create new table with the pinned variable, indexed by UID and date */
			foreach ($t as $id => $subject) {
				$uid = substr($id, 0, 18);
				if ($t[$id][$pinnedvariable] != "") {
					$pinnedLookupTable[$uid]['date'] = substr($t[$id]['EventDateTime'], 0, 10);
					$pinnedLookupTable[$uid]['datetime'] = $t[$id]['EventDateTime'];
				}
			}
			
			//PrintVariable($pinnedLookupTable);
			
			/* loop through the rows */
			foreach ($t as $id => $subject) {
				
				/* loop through each column in the row */
				foreach ($h as $col) {
					
					/* highlight the pinned variable */
					if (trim($col) == $pinnedvariable) {
						$t[$id][$col] = "*" . $t[$id][$col] . "*";
					}
					
					/* check if this column matches the distance variable */
					if (trim($col) == $distancevariable) {
						/* get datetime of the pinned variable, for the same day... */
						
						$uid = substr($id, 0, 18);
						$pinnedvardatetime = $pinnedLookupTable[$uid]['datetime'];
						
						$distvardatetime = $t[$id]['EventDateTime'];
						$t[$id][$distancevariable . "_TimeDistance"] = DatetimeDiff($pinnedvardatetime, $distvardatetime);
					}
				}
			}
		}
		
		/* create table header again, after the new columns have been added */
		$h2 = array();
		foreach ($t as $r => $subj) {
			foreach ($subj as $col => $vals) {
				$h2[$col] = "";
			}
		}
		$h = array_keys($h2);
		
		return array($h, $t, $n);
	}


	/* -------------------------------------------- */
	/* ------- TimelineCorrelationReport ---------- */
	/* -------------------------------------------- */
	function TimelineCorrelationReport($projectid, $a) {

		/* setup some global-ish variables */
		$doseVariable = $a['dosevariable'];
		$doseTimeRange = $a['dosetimerange'];
		$doseDisplayTime = $a['dosedisplaytime'];
		$includeDuration = $a['includeduration'];
		$includeEndDate = $a['includeenddate'];
		$includeHeightWeight = $a['includeheightweight'];
		$blankValuePlaceholder = $a['blankvalueplaceholder'];
		$missingValuePlaceholder = $a['missingvalueplaceholder'];
		$groupByDate = $a['groupbydate'];
		$collapseByVars = $a['collapsevariables'];
		$collapseExpression = $a['collapsebyexpression'];
		$pinnedvariable = trim($a['pinnedvariable']);
		$distancevariable = trim($a['distancevariable']);
		
		/* create the table */
		$t;
		
		if ($projectid == 0) {
			Error("Project is blank. Select a project to generate a report");
			return;
		}
		
		/* get all of the subject information */
		$sqlstring = "select a.*, b.* from subjects a left join enrollment b on a.subject_id = b.subject_id where b.project_id = ? order by a.uid";
		$result = ABQuery($sqlstring, array((int)$projectid), __LINE__);
		$i = 0;
		while ($rowA = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$subjects[$i]['subjectid'] = $rowA['subject_id'];
			$subjects[$i]['uid'] = $rowA['uid'];
			$subjects[$i]['enrollmentid'] = $rowA['enrollment_id'];
			$subjects[$i]['dob'] = $rowA['birthdate'];
			$subjects[$i]['sex'] = $rowA['gender'];
			$subjects[$i]['height'] = $rowA['height'];
			$subjects[$i]['weight'] = $rowA['weight'];
			$subjects[$i]['enrollgroup'] = $rowA['enroll_subgroup'];
			
			$altuids = GetAlternateUIDs($subjects[$i]['subjectid'], $subjects[$i]['enrollmentid']);
			$subjects[$i]['altuids'] = implode2(" | ", $altuids);
			
			$i++;
		}
		
		/* loop through the subjects and add their info to the table */
		$row = 0;
		foreach ($subjects as $i => $subj) {
			$hasdata = false;
			
			$uid = $subj['uid'];
			if ($groupByDate)
				$row = $uid . "0000-00-00";
			else
				$row = $uid . "0000-00-00 00:00:00";
				
			$enrollmentid = $subj['enrollmentid'];
			$age = "";
			
			/* get dose datetimes for this enrollment */
			$interventiondoses = array();
			if ($a['includetimesincedose']) {
				$paramsA = array((int)$enrollmentid);
				$dosestr = CreateSQLSearchString("intervention_name", $doseVariable, $paramsA);
				/* skip when no dose variable was selected */
				if ($dosestr != "") {
					$sqlstringA = "select * from interventions where enrollment_id = ? and ($dosestr)";
					$resultA = ABQuery($sqlstringA, $paramsA, __LINE__);
					$i=0;
					while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {
						/* add the observation info to this row */
						$interventiondoses[$i]['date'] = $rowA['startdate'];
						$interventiondoses[$i]['doseamount'] = $rowA['doseamount'];
						$interventiondoses[$i]['dosekey'] = $rowA['dosekey'];
						$i++;
					}
				}
			}

			/* ----- Get pinned variable info from Pipeline ----- */
			if (($a['pipelineresultname'] != "") && ($a['pipelineid'] != "NONE")) {

				/* get the pipeline result names first (due to MySQL bug which prevents joining in this table in the main query) */
				$resultnameids = array();
				$paramsX = array();
				$sqlstringX = "select * from analysis_resultnames where " . CreateSQLSearchString("result_name", $a['pipelineresultname'], $paramsX);
				$resultX = ABQuery($sqlstringX, $paramsX, __LINE__);
				while ($rowX = mysqli_fetch_array($resultX, MYSQLI_ASSOC)) {
					$resultnameids[] = $rowX['resultname_id'];
					$resultnames[$rowX['resultname_id']] = $rowX['result_name'];
				}

				if (count($resultnameids) > 0) {
					$paramsA = array((int)$projectid);
					$sqlstringA = "SELECT c.study_datetime, c.study_height, c.study_weight, c.study_type, c.study_id, c.study_num, c.study_modality, e.birthdate, TIMESTAMPDIFF( MONTH, e.birthdate, c.study_datetime ) 'ageinmonths', b.* FROM analysis a LEFT JOIN analysis_results b ON a.analysis_id = b.analysis_id LEFT JOIN studies c ON a.study_id = c.study_id LEFT JOIN enrollment d on c.enrollment_id = d.enrollment_id LEFT JOIN subjects e ON d.subject_id = e.subject_id WHERE e.isactive = 1 AND d.project_id = ? AND (" . CreateSQLSearchString("a.pipeline_id", $a['pipelineid'], $paramsA) . ") AND b.result_nameid IN(" . implode(",", array_fill(0, count($resultnameids), "?")) . ") AND b.result_type = 'v' AND e.subject_id = ? ORDER BY c.study_num, c.study_datetime";
					$paramsA = array_merge($paramsA, $resultnameids, array((int)$subj['subjectid']));
					
					$laststudyid = "";
					
					/* create a hash of series datetimes */
					$resultA = ABQuery($sqlstringA, $paramsA, __LINE__);
					if (mysqli_num_rows($resultA) > 0) {
						while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {
							$studyage = $rowA['ageinmonths']/12.0;
							$studydatetime = $rowA['study_datetime'];
							$studynum = $rowA['study_num'];
							$studyid = $rowA['study_id'];
							$studyvisit = $rowA['study_type'];
							$studymodality = strtolower($rowA['study_modality']);
							
							if (($studyage == "") || ($studyage == "null") || ($studyage == 0)) $age = strtotime($studydate) - strtotime($subj['dob']);
							else $age = $studyage;
							
							/* if we should search for a series datetime */
							$variabledatetime = $studydatetime;
							if ($a['pipelineseriesdatetime'] != "") {
								$resultB = null;
								$seriestable = GetSeriesTableName($studymodality);
								if ($seriestable != "") {
									$paramsB = array();
									$sqlstringB = "select series_datetime from `$seriestable` where (" . CreateSQLSearchString("series_protocol", $a['pipelineseriesdatetime'], $paramsB) . ") and study_id = ? limit 1";
									$paramsB[] = (int)$studyid;
									$resultB = ABQuery($sqlstringB, $paramsB, __LINE__);
								}
								if ($resultB && (mysqli_num_rows($resultB) > 0)) {
									$rowB = mysqli_fetch_array($resultB, MYSQLI_ASSOC);
									$variabledatetime = $rowB['series_datetime'];

									if ($groupByDate)
										$row = $uid . substr($rowA['startdate'], 0, 10);
									else
										$row = $uid . $rowA['startdate'];
									
									//$t[$row]['SeriesDateTime'] = $variabledatetime;
								}
							}
							if ($groupByDate)
								$row = $uid . substr($variabledatetime, 0, 10);
							else
								$row = $uid . $variabledatetime;
							
							
							$t[$row]["Pipeline-Time"] = $variabledatetime;
							$t[$row]["Pipeline-Value"] = $rowA['result_value'];
							
							/* need to add the demographic info to every row */
							$t[$row]['UID'] = $subj['uid'];
							$t[$row]['Sex'] = $subj['sex'];
							//$t[$row]['AgeAtEvent'] = $age;
							$t[$row]['EnrollGroup'] = $subj['enrollgroup'];
							//$t[$row]['AltUIDs'] = $subj['altuids'];
							$t[$row]['Pipeline-StudyID'] = $subj['uid'] . $studynum;
							$t[$row]['Pipeline-StudyDateTime'] = $studydatetime;
							$t[$row]['EventDateTime'] = $variabledatetime;
							$t[$row]['VisitType'] = $studyvisit;

							$resultname = trim($resultnames[$rowA['result_nameid']]);
							
							/* add the observation info to this row */
							$t[$row][$resultname] = $rowA['result_value'];

							list($timeSinceDose, $doseamount, $dosekey) = GetTimeSinceDose($doses, $variabledatetime, $doseDisplayTime);
							if ($timeSinceDose != null) {
								$t[$row][$resultname . "_TIMESINCEDOSE_$doseDisplayTime"] = $timeSinceDose;
								$t[$row]['DoseAmount'] = $doseamount;
								$t[$row]['DoseKey'] = $dosekey;
							}
							
							$hasdata = true;
							$laststudyid = $studyid;
						}
						$row++;
					}
				}
				else {
					$n .= "Pipeline results not found using search criteria entered. Check the analysis result name and try again. SQL [$sqlstringX]\n";
				}
			}
			
			/* ---------- Interventions ---------- */
			if (($a['includeallinterventions']) || ($a['interventionname'] != "") || ($a['includeinterventiondetails']) || ($a['dosevariable'] != "")) {
				
				$paramsA = array((int)$enrollmentid);
				$interventionarray = array();
				if ($a['includeallinterventions']) {
					$sqlstringA = "select * from interventions where enrollment_id = ?";
				}
				else {
					
					if (is_array($a['interventionname']))
						$interventionarray = array_merge($interventionarray, $a['interventionname']);
					elseif (($a['interventionname'] != "") && ($a['interventionname'] != null))
						$interventionarray[] = $a['interventionname'];
						
					$interventionarray = array_unique(array_filter(array_map('trim', $interventionarray), 'strlen'));

					$interventionstr = CreateSQLSearchString("intervention_name", $interventionarray, $paramsA);
					if ($interventionstr == "") {
						$sqlstringA = "select * from interventions where enrollment_id = ?";
					}
					else {
						$sqlstringA = "select * from interventions where enrollment_id = ? and ($interventionstr)";
					}
				}
				if (($a['includeallinterventions']) || (count($interventionarray) > 0)) {
					$resultA = ABQuery($sqlstringA, $paramsA, __LINE__);
					while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {

						$interventionname = $rowA['intervention_name'];

						/* attempt to collapse variables based on the expression provided by the user */
						$timepoint = "";
						if ($collapseByVars)
							if ($collapseExpression != "") {
								/* replace all potential regex characters that the user may have entered */
								$preg = preg_quote2($collapseExpression);
								//$n .= "CollapseBy expression after preg_replace2(interventions): [$preg]\n";
								
								/* replace the escaped # and * with the equivalent actual regex chars */
								$preg = str_replace("*", "+", $preg);
								$preg = "/^" . str_replace("#", "(\d+)", $preg) . "/";
								$n .= "Final collapseBy expression (interventions): [$preg]\n";
								preg_match($preg, $interventionname, $matches);
								$timepoint = $matches[1];
								$interventionname = str_replace($timepoint, "", $interventionname);
							}
							else
								$n .= "Collapse variables was selected, but an expression was not specified\n";

						if ($groupByDate || $collapseByVars)
							$row = $uid . substr($rowA['startdate'], 0, 10) . $timepoint;
						else
							$row = $uid . $rowA['startdate'];
						
						if ($collapseByVars)
							$t[$row]['collapseGroup'] = $timepoint;

						$interventionvalue = $rowA['intervention_value'];
						
						$age = AgeOnDate($subj['dob'], $rowA['startdate']);
						
						/* need to add the demographic info to every row */
						$t[$row]['UID'] = $subj['uid'];
						$t[$row]['Sex'] = $subj['sex'];
						if ($includeHeightWeight) {
							$t[$row]['Height'] = $subj['height'];
							$t[$row]['Weight'] = $subj['weight'];
						}
						$t[$row]['AgeAtEvent'] = $age;
						$t[$row]['EnrollGroup'] = $subj['enrollgroup'];
						$t[$row]['AltUIDs'] = $subj['altuids'];

						/* add the intervention info to this row */
						$t[$row]['EventDateTime'] = $rowA['startdate'];
						if ($includeDuration)
							$t[$row][$interventionname . '_DURATION'] = $rowA['duration'];
						if ($includeEndDate)
							$t[$row][$interventionname . '_ENDDATETIME'] = $rowA['enddate'];
						if ($interventionvalue == "")
							$t[$row][$interventionname] = $blankValuePlaceholder;
						else
							$t[$row][$interventionname] = $interventionvalue;

						list($timeSinceDose, $doseamount, $dosekey) = GetTimeSinceDose($doses, $rowA['startdate'], $doseDisplayTime);
						if ($timeSinceDose != null) {
							$t[$row]["$interventionname-TimeSinceDose-$doseDisplayTime"] = $timeSinceDose;
							$t[$row]['DoseAmount'] = $doseamount;
							$t[$row]['DoseKey'] = $dosekey;
						}
						else {
							$n .= $subj['uid'] . ": $interventionname-TimeSinceDose-$doseDisplayTime was null. Comparing DOSE TIMES " . json_encode($doses) . " to ITEM TIME " . $rowA['startdate'] . "\n";
						}

						/* add the intervention details */
						if ($a['includeinterventiondetails']) {
							$t[$row][$interventionname . '_doseamount'] = $rowA['doseamount'];
							$t[$row][$interventionname . '_dosekey'] = $rowA['dosekey'];
						}
						
						$hasdata = true;
					}
				}
			}
			
			/* ----- add a row if the subject had no data ----- */
			if ((!$hasdata) && ($a['includeemptysubjects'] == 1)) {
				$t[$row]['UID'] = $subj['uid'];
				$t[$row]['Sex'] = $subj['sex'];
				if ($includeHeightWeight) {
					$t[$row]['Height'] = $subj['height'];
					$t[$row]['Weight'] = $subj['weight'];
				}
				$t[$row]['EnrollGroup'] = $subj['enrollgroup'];
				$t[$row]['AltUIDs'] = $subj['altuids'];
				$t[$row]['AgeAtEvent'] = $age;
			}
		}

		//PrintVariable($t);
		
		/* create table header */
		$h2 = array();
		foreach ($t as $r => $subj) {
			foreach ($subj as $col => $vals) {
				$h2[$col] = "";
			}
		}
		$h = array_keys($h2);

		return array($h, $t, $n);
	}
	
	
	/* -------------------------------------------- */
	/* ------- PrintCSV --------------------------- */
	/* -------------------------------------------- */
	function PrintCSV($h, $t, $format) {
		
		$csv = "";
		$cols = array();
		
		$csv .= implode2(",", $h) . "\n";
		
		foreach ($t as $id => $subject) {
			$cols = array();
			foreach ($h as $col) {
				if (($t[$id][$col] == "") && ($a['missingvalueplaceholder'] != ""))
					$cols[] = $a['missingvalueplaceholder'];
				else
					$cols[] = $t[$id][$col];
			}
			$csv .= implode2(",", $cols) . "\n";
		}

		header("Content-Description: File Transfer");
		header("Content-Disposition: attachment; filename=NiDB-AnalysisBuilder-$format.csv");
		header("Content-Type: text/plain");
		header("Content-length: " . strlen($csv) . "\n\n");
		header("Content-Transfer-Encoding: text");
		// output csv to the browser
		echo $csv;
	}


	/* -------------------------------------------- */
	/* ------- PrintTable ------------------------- */
	/* -------------------------------------------- */
	function PrintTable($h, $t, $a) {
		$reportformat = $a['reportformat'];
		
		$numcols = count($h);
		$numrows = count($t);
		
		if ($numcols == 0 && $numrows == 0) {
			?>
			No data to display
			<?
			return;
		}
		
		?>
		<span style="padding-left: 15px">Displaying <b><?=$numrows?></b> rows by <b><?=$numcols?></b> columns</span>
		<br><br>
		<table class="summarytable">
			<thead>
				<tr>
				<?
				foreach ($h as $col) {
					?><th><?=htmlspecialchars($col ?? '', ENT_QUOTES)?></th><?
				}
				?>
				</tr>
			</thead>
			<tbody>
				<?
				foreach ($t as $id => $subject) {
					?>
					<tr>
					<?
						foreach ($h as $col) {
							if (is_numeric($t[$id][$col]) && (strpos($t[$id][$col], '.') !== false))
								$disp = number_format($t[$id][$col], 3);
							else
								if (($t[$id][$col] == "") && ($a['missingvalueplaceholder'] != ""))
									$disp = $a['missingvalueplaceholder'];
								else
									$disp = $t[$id][$col];
							?><td><?=htmlspecialchars($disp ?? '', ENT_QUOTES)?></td><?
						}
					?>
					</tr>
				<? } ?>
			</tbody>
		</table>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DatetimeDiff ----------------------- */
	/* -------------------------------------------- */
	function DatetimeDiff($datetime1, $datetime2) {
		if ($datetime1 == "") return "";
		if ($datetime2 == "") return "";
		
		$time1 = strtotime($datetime1);
		$time2 = strtotime($datetime2);
		
		return round(abs($time1 - $time2) / 60,1);
	}


	/* -------------------------------------------- */
	/* ------- AgeOnDate -------------------------- */
	/* -------------------------------------------- */
	/* returns the age in years on $date, or '' if the birth date or the date is unknown (blank or zero) */
	function AgeOnDate($dob, $date) {
		foreach (array($dob, $date) as $d) {
			if ((int)substr((string)$d, 0, 4) < 1)
				return '';
		}
		$dob = date_create($dob);
		$date = date_create($date);
		if (!$dob || !$date)
			return '';
		return date_diff($date, $dob)->format("%a")/365.25;
	}


	/* -------------------------------------------- */
	/* ------- GetTimeSinceDose ------------------- */
	/* -------------------------------------------- */
	function GetTimeSinceDose($doses, $event, $doseDisplayTime) {
		$eventParts = date_parse($event);
		
		//PrintVariable($eventParts);
		$dosetimes = array();
		//foreach ($doses as $d) {
		//	$dosetimes[] = $d['date'];
		//}
		
		//PrintVariable($doses);
		
		$timeSinceDose = null;
		foreach ($doses as $d) {
			//PrintVariable($d);
			
			$dtime = $d['date'];
			$doseamount = $d['doseamount'];
			$dosekey = $d['dosekey'];
			
			$dtimeParts = date_parse($dtime);
			
			/* check if the event is on the same date as the dose datetime */
			if ( ($eventParts['day'] == $dtimeParts['day']) && ($eventParts['month'] == $dtimeParts['month']) && ($eventParts['years'] == $dtimeParts['years']) ) {
				/* get date diff in seconds */
				$dt = strtotime($dtime);
				$et = strtotime($event);

				$timeSinceDose = $et - $dt;
				
				if ($doseDisplayTime == "min")
					$timeSinceDose = $timeSinceDose/60;
				if ($doseDisplayTime == "hour")
					$timeSinceDose = $timeSinceDose/60/60;
				
				break;
			}
		}
		
		return array($timeSinceDose, $doseamount, $dosekey);
	}


	/* -------------------------------------------- */
	/* ------- ABQuery ---------------------------- */
	/* -------------------------------------------- */
	/* prepare + bind + run a query with a variable number of parameters.
	   ints bind as 'i', everything else as 's' */
	function ABQuery($sqlstring, $params, $line) {
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		if (count($params) > 0) {
			$types = "";
			foreach ($params as $p)
				$types .= is_int($p) ? 'i' : 's';
			mysqli_stmt_bind_param($stmt, $types, ...$params);
		}
		return MySQLiBoundQuery($stmt, __FILE__, $line, $sqlstring, $params);
	}


	/* -------------------------------------------- */
	/* ------- CreateSQLSearchString -------------- */
	/* -------------------------------------------- */
	function CreateSQLSearchString($variable, $str, &$params) {
		/* input string can be in the following format, and the output should be the adjacent format
		   taskname				variable = ?	(taskname)
		   task*				variable like ?	(task%)
		   'task*'				variable = ?	(task*)
		   $variable must be a hardcoded column name; each value is appended to $params
		   (in placeholder order) for binding by the caller
		*/
		//PrintVariable($variable);
		//PrintVariable($str);
		
		if (is_array($str))
			$str2 = implode2(",", $str);
		else
			$str2 = $str;

		$strings = array();
		/* split string by commas */
		$parts = explode(",", $str2);
		foreach ($parts as $item) {
			$s = trim($item);

			if (($s != "*") && ($s != "")) {
				/* check if it has apostrophes at beginning and end */
				if ( ($s[0] == "'") && (substr($s,-1) == "'") ) {
					$params[] = trim($s, "'");
					$strings[] = "($variable = ?)";
				}
				else {
					if (contains($s, "*")) {
						$params[] = str_replace("*", "%", $s);
						$strings[] = "($variable like ?)";
					}
					else {
						$params[] = $s;
						$strings[] = "($variable = ?)";
					}
				}
			}
			elseif ($s == "*") {
				$strings[] = "($variable like '%')";
			}
		}
		
		return implode2(" or ", $strings);
	}
	
?>


<? include("footer.php") ?>
