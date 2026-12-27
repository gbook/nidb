<?
 // ------------------------------------------------------------------------------
 // NiDB mrqcchecklist.php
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
?>

<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB - Advanced mriqc</title>
	</head>

<body>
	<div id="wrapper">
<?
	require "functions.php";
	require "includes_php.php";
	require "includes_html.php";
	require "menu.php";

	/* ----- setup variables ----- */
	$action = GetVariable("action");
	$id = (int)GetVariable("id");
	$projectid = (int)GetVariable("projectid");

	/* determine action */
	switch ($action) {
		case 'viewmriqc':
			Viewmriqc($projectid);
			break;
		default:
			Viewmriqc($projectid);
	}
	
	
	/* ------------------------------------ functions ------------------------------------ */
	
	/* -------------------------------------------- */
	/* ------- Viewmriqc -------------------------- */
	/* -------------------------------------------- */
	function Viewmriqc($projectid) {
		$projectid = (int)$projectid;

		/* requires View Data on the project (N95). GetPerm() treats project 0 as 'any project', so check that first */
		$perms = GetCurrentUserProjectPermissions(array($projectid));
		if (($projectid < 1) || !GetPerm($perms, 'viewdata', $projectid)) {
			Error("You do not have permission to view this project's data");
			return;
		}

		$rowdata = array();
		$alldata = array();
		$vals = array(); /* non-blank values of each metric, for its min/max color scale */

		/* get list of qc metrics */
		$resultNames = array();
		$sqlstring = "select distinct(g.qcresult_name) from mr_series a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id left join qc_moduleseries e on a.mrseries_id = e.series_id join qc_results f on e.qcmoduleseries_id = f.qcmoduleseries_id left join qc_resultnames g on f.qcresultname_id = g.qcresultname_id where c.project_id = ? and e.modality = 'mr' and g.qcresult_type = 'number'";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $projectid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$projectid]);
		mysqli_stmt_close($stmt);
		if (mysqli_num_rows($result) > 0){
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$resultNames[] = $row['qcresult_name'];
			}
		}
		$itemsToRemove = array("provenance", "bids_meta");
		foreach ($itemsToRemove as $item) {
			if (($key = array_search($item, $resultNames)) !== false) { unset($resultNames[$key]); }
		}
		
		$resultNames = array_values($resultNames);
		natsort($resultNames);
		
		/* get list of series associated with this project - populate a template table containing all subject/study/series */
		$sqlstring = "select a.*, b.study_num, d.uid, d.subject_id from mr_series a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where c.project_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $projectid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$projectid]);
		mysqli_stmt_close($stmt);
		if (mysqli_num_rows($result) > 0){
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$seriesRowID = $row['mrseries_id'];
				$studyRowID = $row['study_id'];
				$subjectRowID = $row['subject_id'];
				$seriesnum = $row['series_num'];
				$studynum = $row['study_num'];
				$uid = $row['uid'];
				$desc = $row['series_desc'];
				
				//$alldata[$uid][$studynum][$seriesnum][''] = "";
				$alldata[$uid][$studynum][$seriesnum]['desc'] = $desc;
				$alldata[$uid][$studynum][$seriesnum]['subjectid'] = $subjectRowID;
				$alldata[$uid][$studynum][$seriesnum]['studyid'] = $studyRowID;
			}
		}
		
		$sqlstring = "select a.*, b.study_num, d.uid, d.subject_id, e.*, f.*, g.* from mr_series a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id left join qc_moduleseries e on a.mrseries_id = e.series_id join qc_results f on e.qcmoduleseries_id = f.qcmoduleseries_id left join qc_resultnames g on f.qcresultname_id = g.qcresultname_id where c.project_id = ? and e.modality = 'mr' and g.qcresult_type = 'number'";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $projectid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$projectid]);
		mysqli_stmt_close($stmt);
		if (mysqli_num_rows($result) > 0){
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$seriesRowID = $row['mrseries_id'];
				$studyRowID = $row['study_id'];
				$subjectRowID = $row['subject_id'];
				$seriesnum = $row['series_num'];
				$studynum = $row['study_num'];
				$uid = $row['uid'];
				$resultname = $row['qcresult_name'];
				$resulttype = $row['qcresult_type'];
				if ($resulttype == "number")
					$value = $row['qcresults_valuenumber'];
				else
					$value = $row['qcresults_valuetext'];
				
				//if ($uid != $lastuid) { $rowhighlight = 1; }
				//else { $rowhighlight = 0; }
				
				$alldata[$uid][$studynum][$seriesnum][$resultname] = $value;
				
				//$rowdata[] = "{ subjectRowID: $subjectRowID, studyRowID: $studyRowID, rowhighlight: $rowhighlight, uid: \"$uid\", studynum: $studynum }";

				//$lastuid = $uid;
			}
			
			//PrintVariable($alldata);

			/* transform the data into 1 row for each series, and 1 column for each qc metric */
			foreach ($alldata as $uid => $studies) {
				foreach ($studies as $studynum => $series) {
					foreach ($series as $seriesnum => $metrics) {
						$seriesdesc = $metrics['desc'] ?? '';
						$subjectRowID = $metrics['subjectid'] ?? '';
						$studyRowID = $metrics['studyid'] ?? '';
						
						$gridrow = array('subjectid' => (int)$subjectRowID, 'studyid' => (int)$studyRowID, 'uid' => (string)$uid, 'studynum' => (string)$studynum, 'seriesnum' => (string)$seriesnum, 'seriesdesc' => (string)$seriesdesc);
						foreach (array_values($resultNames) as $i => $metric) {
							/* a series doesn't necessarily have every metric */
							$value = $metrics[$metric] ?? null;
							if (is_numeric($value) && is_finite((float)$value)) {
								$value = (float)$value;
								$vals[$metric][] = $value;
								$gridrow["metric$i"] = round($value, 3);
							}
							else {
								$gridrow["metric$i"] = null;
							}
						}
						$rowdata[] = $gridrow;
					}
				}
			}
			
			/* one column per metric. The field is a plain key because a metric name can contain characters
			   that ag-grid treats as a nested path */
			$metriccols = array();
			foreach (array_values($resultNames) as $i => $metric) {
				/* a metric with no values at all has no range (min/max of an empty array is fatal in PHP 8) */
				$metricvals = $vals[$metric] ?? array();
				$metriccols[] = array(
					'field' => "metric$i",
					'name' => (string)$metric,
					'min' => (count($metricvals) > 0) ? min($metricvals) : 0,
					'max' => (count($metricvals) > 0) ? max($metricvals) : 0
				);
			}

			/* series descriptions come from DICOM headers, so they are encoded to be safe inside <script> (N95) */
			$jsonflags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
			
			?>
			<!-- Include the JS for AG Grid -->
			<script src="https://cdn.jsdelivr.net/npm/ag-grid-community/dist/ag-grid-community.min.noStyle.js"></script>

			<br>
			<div class="ui text container">
				<span id="updateresult"></span>
			</div>
		  
			<div class="ui top attached yellow segment">
				<div class="ui grid">
					<div class="eight wide column">
						<h2 class="ui header">
							Advanced MR quality metrics
							<div class="sub header">Derived from <tt>mriqc</tt></div>
						</h2>
					</div>
					<div class="right aligned seven wide column">
						<div class="ui small basic primary compact button" onClick="onBtnExport()"><i class="file excel outline icon"></i> Export table as .csv</div> &nbsp;
					</div>
				</div>
			</div>
			<div id="myGrid" class="ag-theme-alpine" style="height: 60vh"></div>
			<style>
				.rowhighlight {
					border-top: 2px solid #888;
				}
			</style>
			<script type="text/javascript">
				const myTheme = agGrid.themeQuartz.withParams({
					borderColor: "#ccc",
					wrapperBorder: false,
					headerRowBorder: false,
					rowBorder: { style: "solid" },
					columnBorder: { style: "solid" },
				});
			
				let gridApi;

				function onBtnExport() {
					gridApi.exportDataAsCsv( {allColumns: false} );
				}			

				/* a link as an element, so the text is never parsed as HTML */
				function CellLink(url, text) {
					const a = document.createElement("a");
					a.href = url;
					a.textContent = text;
					return a;
				}

				const rowData = <?=json_encode($rowdata, $jsonflags)?>;
				const metricColumns = <?=json_encode($metriccols, $jsonflags)?>;

				/* color of a metric value: green at the metric's min, yellow in the middle, red at its max */
				function MetricCellStyle(value, min, max) {
					if ((value === '') || (value === null) || (value === undefined))
						return { backgroundColor: 'rgb(255, 255, 255)' };
					const weight = (max > min) ? (value - min)/(max - min) : 0;
					const red = (weight < 0.5) ? 102 + (255 - 102)*(weight/0.5) : 255;
					const green = (weight < 0.5) ? 255 : 255 - (255 - 102)*((weight - 0.5)/0.5);
					return { backgroundColor: 'rgb(' + Math.round(red) + ', ' + Math.round(green) + ', 102)' };
				}

				// Grid Options are properties passed to the grid
				const gridOptions = {
					theme: myTheme,

					// each entry here represents one column
					columnDefs: [
						{ field: 'subjectid', hide: true },
						{ field: 'studyid', hide: true },
						{ field: 'rowhighlight', hide: true },
						{
							headerName: "UID",
							field: "uid",
							pinned: 'left',
							width: 150,
							cellRenderer: function(params) {
								return CellLink("subjects.php?id=" + encodeURIComponent(params.data.subjectid), params.value);
							}
						},
						{
							headerName: "Study",
							field: "studynum",
							editable: false,
							cellRenderer: function(params) {
								return CellLink("studies.php?id=" + encodeURIComponent(params.data.studyid), params.value);
							}
						},
						{ headerName: "Series", field: "seriesnum", editable: false },
						{ headerName: "SeriesDesc", field: "seriesdesc", editable: false },
						...metricColumns.map(function(col) {
							return {
								headerName: col.name,
								field: col.field,
								editable: false,
								type: 'rightAligned',
								valueFormatter: function(params) { return (params.value == null) ? '' : Number(params.value).toFixed(3); },
								cellStyle: function(params) { return MetricCellStyle(params.value, col.min, col.max); }
							};
						})
					],

					rowData: rowData,
					
					// default col def properties get applied to all columns
					defaultColDef: {sortable: true, filter: true, resizable: true, cellStyle: {fontSize: '12px'}},
					rowClassRules: {
						// row style expression
						'rowhighlight': 'data.rowhighlight == 1',
					},

					//rowSelection: { mode: 'multiRow' }, // allow rows to be selected
					//rowMultiSelectWithClick: true,
					animateRows: false, // have rows animate to new positions when sorted
					//onFirstDataRendered: onFirstDataRendered,
					//stopEditingWhenCellsLoseFocus: true,
					undoRedoCellEditing: true,
					suppressMovableColumns: true,
					autoSizeStrategy: { type: 'fitCellContents' }
				};

				$( document ).ready(function() {
					// get div to host the grid
					const eGridDiv = document.getElementById("myGrid");
					
					// new grid instance, passing in the hosting DIV and Grid Options
					//new agGrid.Grid(eGridDiv, gridOptions);
					gridApi = agGrid.createGrid(eGridDiv, gridOptions);
					
					autoSizeAll(false);
				});
				
				function autoSizeAll(skipHeader) {
					const allColumnIds = [];
					//gridOptions.columnApi.getColumns().forEach((column) => {
					gridApi.getColumns().forEach((column) => {
						allColumnIds.push(column.getId());
					});

					//gridOptions.columnApi.autoSizeColumns(allColumnIds, skipHeader);
					gridApi.autoSizeColumns(allColumnIds, skipHeader);
				}

				/* condense the spacing */
				document.documentElement.style.setProperty("--ag-spacing", `2.0px`);
				
			</script>
			<?
		}
		else {
			?>
			No MR series for this project
			<?
		}
	}	
	
?>

<? include("footer.php") ?>
