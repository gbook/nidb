<?
 // ------------------------------------------------------------------------------
 // NiDB mrseriesqa.php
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
		<title>NiDB - MRI quality control</title>
	</head>
	<script language="javascript" type="text/javascript" src="scripts/flot/jquery.js"></script>
	<!--<script language="javascript" type="text/javascript" src="scripts/flot/jquery.canvaswrapper.js"></script>-->
	<script language="javascript" type="text/javascript" src="scripts/flot/jquery.colorhelpers.js"></script>
	<script language="javascript" type="text/javascript" src="scripts/flot/jquery.flot.js"></script>
	<!--<script language="javascript" type="text/javascript" src="scripts/flot/jquery.flot.saturated.js"></script>-->
	<!--<script language="javascript" type="text/javascript" src="scripts/flot/jquery.flot.browser.js"></script>-->
	<!--<script language="javascript" type="text/javascript" src="scripts/flot/jquery.flot.drawSeries.js"></script>-->
	<!--<script language="javascript" type="text/javascript" src="scripts/flot/jquery.flot.uiConstants.js"></script>-->

<body style="padding: 20px">

<?
	//require "config.php";
	require "functions.php";
	require "includes_php.php";
	require "includes_html.php";

	$id = (int)GetVariable("id");

	/* get the path to the QA info */
	$sqlstring = "select a.*, b.study_num, c.project_id, d.uid from mr_series a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.mrseries_id = ?";
	$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
	mysqli_stmt_bind_param($stmt, 'i', $id);
	$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
	mysqli_stmt_close($stmt);
	$row = mysqli_fetch_array($result, MYSQLI_ASSOC);

	/* View Data on the series' project is required. A missing series gets the same message, so IDs can't be probed */
	$projectid = (int)($row['project_id'] ?? 0);
	if (!$row || (!IsAdminUser() && (($projectid < 1) || !GetPerm(GetCurrentUserProjectPermissions(array($projectid)), 'viewdata', $projectid)))) {
		?><div class="ui error message">Series not found, or you do not have permission to view its data</div></body></html><?
		exit(0);
	}

	$series_num = trim($row['series_num'] ?? '');
	$study_num = trim($row['study_num'] ?? '');
	$uid = trim($row['uid'] ?? '');
	if (($uid == '') || ($study_num == '') || ($series_num == '')) {
		?><div class="ui error message">This series has no data directory (blank UID, study number, or series number)</div></body></html><?
		exit(0);
	}
	
	$thumbpath = $GLOBALS['cfg']['archivedir'] . "/$uid/$study_num/$series_num/thumb.png";
	$qapath = $GLOBALS['cfg']['archivedir'] . "/$uid/$study_num/$series_num/qa";
	$motionfile = "$qapath/MotionCorrection.txt";
	$movex = $movey = $movez = $movepi = $movero = $moveya = array();
	if (file_exists($motionfile)) {
		foreach (file($motionfile) as $line) {
			$parts = preg_split('/\s+/', trim($line));
			/* skip blank or incomplete lines */
			if ((count($parts) < 6) || (count(array_filter(array_slice($parts, 0, 6), 'is_numeric')) < 6))
				continue;

			$movepi[] = (float)$parts[0];
			$movero[] = (float)$parts[1];
			$moveya[] = (float)$parts[2];
			$movex[] = (float)$parts[3];
			$movey[] = (float)$parts[4];
			$movez[] = (float)$parts[5];
		}
	}

	if (count($movex) > 0) {
		$minx = min($movex);
		$miny = min($movey);
		$minz = min($movez);
		$minpitch = min($movepi);
		$minroll = min($movero);
		$minyaw = min($moveya);
		
		$maxx = max($movex);
		$maxy = max($movey);
		$maxz = max($movez);
		$maxpitch = max($movepi);
		$maxroll = max($movero);
		$maxyaw = max($moveya);
		
		$stdx = StdDev($movex);
		$stdy = StdDev($movey);
		$stdz = StdDev($movez);
		$stdpitch = StdDev($movepi);
		$stdroll = StdDev($movero);
		$stdyaw = StdDev($moveya);
		
		$rangex = abs($minx) + abs($maxx);
		$rangey = abs($miny) + abs($maxy);
		$rangez = abs($minz) + abs($maxz);
		$rangepitch = abs($minpitch) + abs($maxpitch);
		$rangeroll = abs($minroll) + abs($maxroll);
		$rangeyaw = abs($minyaw) + abs($maxyaw);
	?>
	<br>
	<h3 class="ui orange horizontal divider header"><i class="grey random icon"></i> Motion Correction</h3>
	<br>

	<table>
		<tr>
			<td align="center">
				<b>Translation</b>
				<div id="movementgraph" style="width:600px;height:180px;"></div>
			</td>
			<td>
				<table style="font-size:10pt">
					<tr style="font-weight: bold">
						<td align="center"></td>
						<td align="center">Movement <span style="font-weight: normal; font-size: 8pt; color: gray">mm</span></td>
						<td align="center">Total <span style="font-weight: normal; font-size: 8pt; color: gray">mm</span></td>
					</tr>
					<tr>
						<td><b>X</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($minx,2)?> &emsp;<?=number_format($maxx,2)?></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangex,2)?></b> &plusmn;<?=number_format($stdx,2)?></td>
					</tr>
					<tr>
						<td><b>Y</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($miny,2)?> &emsp;<?=number_format($maxy,2)?></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangey,2)?></b> &plusmn;<?=number_format($stdy,2)?></td>
					</tr>
					<tr>
						<td><b>Z</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($minz,2)?> &emsp;<?=number_format($maxz,2)?></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangez,2)?></b> &plusmn;<?=number_format($stdz,2)?></td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
	
	<table>
		<tr>
			<td align="center">
				<b>Rotation</b>
				<div id="rotationgraph" style="width:600px;height:180px;"></div>
			</td>
			<td>
				<table style="font-size:10pt">
					<tr style="font-weight: bold">
						<td align="center"></td>
						<td align="center">Rotation <span style="font-weight: normal; font-size: 8pt; color: gray">mm</span></td>
						<td align="center">Total <span style="font-weight: normal; font-size: 8pt; color: gray">mm</span></td>
					</tr>
					<tr>
						<td><b>Pitch</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($minpitch,2)?>&deg; &emsp;<?=number_format($maxpitch,2)?>&deg;</td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangepitch,2)?></b> &plusmn;<?=number_format($stdpitch,2)?></td>
					</tr>
					<tr>
						<td><b>Roll</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($minroll,2)?>&deg; &emsp;<?=number_format($maxroll,2)?>&deg;</td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangeroll,2)?></b> &plusmn;<?=number_format($stdroll,2)?></td>
					</tr>
					<tr>
						<td><b>Yaw</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($minyaw,2)?>&deg; &emsp;<?=number_format($maxyaw,2)?>&deg;</td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangeyaw,2)?></b> &plusmn;<?=number_format($stdyaw,2)?></td>
					</tr>
				</table>
			</td>
		</tr>
	</table>

	<?
		/* velocity is the change in position between volumes, the same as moduleMRIQA::GetMovementStats(). It's calculated
		   here because older MotionCorrection2.txt files were written without separators, and can't be read (N131) */
		$accx = Differences($movex);
		$accy = Differences($movey);
		$accz = Differences($movez);
		$hasaccel = (count($accx) > 0) && (count($accy) > 0) && (count($accz) > 0);

		if ($hasaccel) {
		$minax = min($accx);
		$minay = min($accy);
		$minaz = min($accz);
		$maxax = max($accx);
		$maxay = max($accy);
		$maxaz = max($accz);
		$rangeax = abs($minax) + abs($maxax);
		$rangeay = abs($minay) + abs($maxay);
		$rangeaz = abs($minaz) + abs($maxaz);
		$stdax = StdDev($accx);
		$stday = StdDev($accy);
		$stdaz = StdDev($accz);
	?>

	<table>
		<tr>
			<td align="center">
				<b>Velocity</b>
				<div id="accelgraph" style="width:600px;height:180px;"></div>
			</td>
			<td>
				<table style="font-size:10pt">
					<tr style="font-weight: bold">
						<td align="center"></td>
						<td align="center">Velocity <span style="font-weight: normal; font-size: 8pt; color: gray">mm/volume</span></td>
						<td align="center">Total <span style="font-weight: normal; font-size: 8pt; color: gray">mm/volume</span></td>
					</tr>
					<tr>
						<td><b>X</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($minax,2)?> &emsp;<?=number_format($maxax,2)?></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangeax,2)?></b> &plusmn;<?=number_format($stdax,2)?></td>
					</tr>
					<tr>
						<td><b>Y</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($minay,2)?> &emsp;<?=number_format($maxay,2)?></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangeay,2)?></b> &plusmn;<?=number_format($stday,2)?></td>
					</tr>
					<tr>
						<td><b>Z</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($minaz,2)?> &emsp;<?=number_format($maxaz,2)?></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangeaz,2)?></b> &plusmn;<?=number_format($stdaz,2)?></td>
					</tr>
				</table>
			</td>
		</tr>
	</table>

	<?
		}

		/* one value per line */
		$fmint = ReadNumberColumn("$qapath/meanIntensityOverTime.txt");
		if (count($fmint) > 0) {
		$minmint = min($fmint);
		$maxmint = max($fmint);
		$rangemint = $maxmint - $minmint;
		$stdmint = StdDev($fmint);
	?>

	<table>
		<tr>
			<td align="center">
				<b>Image Intensity</b>
				<div id="intensitygraph" style="width:600px;height:180px;"></div>
			</td>
			<td>
				<table style="font-size:10pt">
					<tr style="font-weight: bold">
						<td align="center"></td>
						<td align="center">Voxel Intensity <span style="font-weight: normal; font-size: 8pt; color: gray">intensity</span></td>
						<td align="center">Range <span style="font-weight: normal; font-size: 8pt; color: gray">intensity</span></td>
					</tr>
					<tr>
						<td><b>Mean Intensity</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($minmint,2)?> &emsp;<?=number_format($maxmint,2)?></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangemint,2)?></b> &plusmn;<?=number_format($stdmint,2)?></td>
					</tr>
				</table>
			</td>
		</tr>
	</table>

	<?
		}

		/* the first number on each line (fslstats writes X, Y, and Z) */
		$fcogmm = ReadNumberColumn("$qapath/centerOfGravityOverTimeMM.txt");
		if (count($fcogmm) > 0) {
		$mincogmm = min($fcogmm);
		$maxcogmm = max($fcogmm);
		$rangecogmm = $maxcogmm - $mincogmm;
		$stdcogmm = StdDev($fcogmm);
	?>

	<table>
		<tr>
			<td align="center">
				<b>Center of Gravity</b>
				<div id="cogmmgraph" style="width:600px;height:180px;"></div>
			</td>
			<td>
				<table style="font-size:10pt">
					<tr style="font-weight: bold">
						<td align="center"></td>
						<td align="center">Center of Gravity <span style="font-weight: normal; font-size: 8pt; color: gray">mm</span></td>
						<td align="center">Range <span style="font-weight: normal; font-size: 8pt; color: gray">mm</span></td>
					</tr>
					<tr>
						<td><b>Location</b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($mincogmm,2)?> &emsp;<?=number_format($maxcogmm,2)?></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($rangecogmm,2)?></b> &plusmn;<?=number_format($stdcogmm,2)?></td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
	
	<? } ?>

	<script id="source" language="javascript" type="text/javascript">
		$(function () {
			var movex = [<?=PlotPoints($movex)?>];
			var movey = [<?=PlotPoints($movey)?>];
			var movez = [<?=PlotPoints($movez)?>];
			$.plot($("#movementgraph"), [ { label: "x (mm)", color: '#F00', data: movex }, { label: "y (mm)", color: '#4B4', data: movey }, { label: "z (mm)", color: '#00F', data: movez } ]);

			<? if ($hasaccel) { ?>
			var accx = [<?=PlotPoints($accx)?>];
			var accy = [<?=PlotPoints($accy)?>];
			var accz = [<?=PlotPoints($accz)?>];
			$.plot($("#accelgraph"), [ { label: "x (mm/volume)", color: '#F00', data: accx }, { label: "y (mm/volume)", color: '#4B4', data: accy }, { label: "z (mm/volume)", color: '#00F', data: accz } ]);

			<? } ?>
			var movepi = [<?=PlotPoints($movepi)?>];
			var movero = [<?=PlotPoints($movero)?>];
			var moveya = [<?=PlotPoints($moveya)?>];
			$.plot($("#rotationgraph"), [ { label: "pitch (deg)", color: '#F00', data: movepi }, { label: "roll (deg)", color: '#4B4', data: movero }, { label: "yaw (deg)", color: '#00F', data: moveya } ]);
			
			<? if (count($fmint) > 0) { ?>
			var mint = [<?=PlotPoints($fmint)?>];
			$.plot($("#intensitygraph"), [ { label: "intensity (mean)", color: '#F00', data: mint } ]);
			<? } ?>

			<? if (count($fcogmm) > 0) { ?>
			var mcogmm = [<?=PlotPoints($fcogmm)?>];
			$.plot($("#cogmmgraph"), [ { label: "COG (mm)", color: '#F00', data: mcogmm } ]);
			<? } ?>
		});
	</script>
	<?
	}
	?>

	<br>
	<h3 class="ui orange horizontal divider header"><i class="grey image icon"></i> Thumbnails</h3>
	<br>
	
	<div class="ui four column grid">
		<div class="column">
			<!-- Thumbnail -->
			<div class="ui card">
				<div class="image">
					<? if (file_exists($thumbpath)) { ?>
					<img style="border: solid 1px #666666; max-width:400" src="data:image/png;base64,<?=base64_encode(file_get_contents("$thumbpath"))?>">
					<? } else { ?>
					<i class="ui huge disabled grey image icon"></i>
					<? } ?>
				</div>
				<div class="content">
					<div class="header">Middle slice</div>
					<div class="meta">
						<?=$thumbpath?>
					</div>
					<div class="description">
						<? if (!file_exists($thumbpath)) { ?>
						Thumbnail does not exist
						<? } ?>
					</div>
				</div>
			</div>
		</div>
		<div class="column">
			<!-- FFT -->
			<div class="ui card">
				<div class="image">
					<? if (file_exists("$qapath/thumb_fft.png")) { ?>
					<img style="border: solid 1px #666666; max-width:400" src="data:image/png;base64,<?=base64_encode(file_get_contents("$qapath/thumb_fft.png"))?>">
					<? } else { ?>
					<i class="ui huge disabled grey image icon"></i>
					<? } ?>
				</div>
				<div class="content">
					<div class="header">FFT (single slice)</div>
					<div class="meta">
						<?="$qapath/thumb_fft.png"?>
					</div>
					<div class="description">
						<? if (!file_exists("$qapath/thumb_fft.png")) { ?>
						Thumbnail does not exist
						<? } ?>
					</div>
				</div>
			</div>
		</div>
		<div class="column">
			<!-- Radial average -->
			<div class="ui card">
				<div class="image">
					<? if (file_exists("$qapath/histogram.png")) { ?>
					<img style="border: solid 1px #666666; max-width:400" src="data:image/png;base64,<?=base64_encode(file_get_contents("$qapath/histogram.png"))?>">
					<? } else { ?>
					<i class="ui huge disabled grey image icon"></i>
					<? } ?>
				</div>
				<div class="content">
					<div class="header">Radial average of FFT</div>
					<div class="meta">
						<?="$qapath/histogram.png"?>
					</div>
					<div class="description">
						<? if (!file_exists("$qapath/histogram.png")) { ?>
						Thumbnail does not exist
						<? } ?>
					</div>
				</div>
			</div>
		</div>
		<div class="column">
			<!-- FFT 1D -->
			<div class="ui card">
				<div class="image">
					<? if (file_exists("$qapath/thumb_fft_1d.png")) { ?>
					<img style="border: solid 1px #666666; max-width:400" src="data:image/png;base64,<?=base64_encode(file_get_contents("$qapath/thumb_fft_1d.png"))?>">
					<? } else { ?>
					<i class="ui huge disabled grey image icon"></i>
					<? } ?>
				</div>
				<div class="content">
					<div class="header">FFT 1D</div>
					<div class="meta">
						<?="$qapath/thumb_fft_1d.png"?>
					</div>
					<div class="description">
						<? if (!file_exists("$qapath/thumb_fft_1d.png")) { ?>
						Thumbnail does not exist
						<? } ?>
					</div>
				</div>
			</div>
		</div>
	</div>

	<br>
	<h3 class="ui orange horizontal divider header"><i class="grey images icon"></i> Timeseries Thumbnails</h3>
	<br>
	<div class="ui four column grid">
		<?
			list($minMean, $maxMean) = ReadMinMax("$qapath/minMaxMean.txt");
			list($minSigma, $maxSigma) = ReadMinMax("$qapath/minMaxSigma.txt");
			list($minVariance, $maxVariance) = ReadMinMax("$qapath/minMaxVariance.txt");
		?>
		
		<? if (file_exists("$qapath/Tmean.png")) { ?>
		<div class="column">
			<!-- Timeseries mean -->
			<div class="ui card">
				<div class="image">
					<? if (file_exists("$qapath/Tmean.png")) { ?>
					<img style="border: solid 1px #666666; max-width:400" src="data:image/png;base64,<?=base64_encode(file_get_contents("$qapath/Tmean.png"))?>">
					<? } else { ?>
					<i class="ui huge disabled grey image icon"></i>
					<? } ?>
				</div>
				<div class="content">
					<div class="header">Mean</div>
					<div class="meta">
						<?="$qapath/Tmean.png"?>
					</div>
					<div class="description">
						Voxel intensity: <?=number_format($minMean,1)?> to <?=number_format($maxMean,1)?>
					</div>
				</div>
			</div>
		</div>
		<? } ?>
		
		<? if (file_exists("$qapath/Tsigma.png")) { ?>
		<div class="column">
			<!-- Timeseries stddev -->
			<div class="ui card">
				<div class="image">
					<? if (file_exists("$qapath/Tsigma.png")) { ?>
					<img style="border: solid 1px #666666; max-width:400" src="data:image/png;base64,<?=base64_encode(file_get_contents("$qapath/Tsigma.png"))?>">
					<? } else { ?>
					<i class="ui huge disabled grey image icon"></i>
					<? } ?>
				</div>
				<div class="content">
					<div class="header">Stddev</div>
					<div class="meta">
						<?="$qapath/Tsigma.png"?>
					</div>
					<div class="description">
						Voxel intensity: <?=number_format($minSigma,1)?> to <?=number_format($maxSigma,1)?>
					</div>
				</div>
			</div>
		</div>
		<? } ?>
		
		<? if (file_exists("$qapath/Tvariance.png")) { ?>
		<div class="column">
			<!-- Timeseries mean -->
			<div class="ui card">
				<div class="image">
					<? if (file_exists("$qapath/Tvariance.png")) { ?>
					<img style="border: solid 1px #666666; max-width:400" src="data:image/png;base64,<?=base64_encode(file_get_contents("$qapath/Tvariance.png"))?>">
					<? } else { ?>
					<i class="ui huge disabled grey image icon"></i>
					<? } ?>
				</div>
				<div class="content">
					<div class="header">Variance</div>
					<div class="meta">
						<?="$qapath/Tvariance.png"?>
					</div>
					<div class="description">
						Voxel intensity: <?=number_format($minVariance,1)?> to <?=number_format($maxVariance,1)?>
					</div>
				</div>
			</div>
		</div>
		<? } ?>
	</div>
	
	<h3 class="ui orange horizontal divider header"><i class="grey puzzle piece icon"></i> QC Modules</h3>
	<br>
	
	<table class="ui collapsing celled compact table">
		<thead>
			<tr>
				<th>QC Module</th>
				<th>Result</th>
				<th>Value</th>
			</tr>
		</thead>
	<?
		$sqlstring = "select * from qc_results a left join qc_moduleseries b on a.qcmoduleseries_id = b.qcmoduleseries_id left join qc_modules c on b.qcmodule_id = c.qcmodule_id where b.series_id = ? and b.modality = 'mr' order by b.qcmodule_id";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);
		$graphnum = 0;
		$lastmoduleid = null;
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			//PrintVariable($row,'row');
			$number = (string)($row['qcresults_valuenumber'] ?? '');
			$text = (string)($row['qcresults_valuetext'] ?? '');
			$file = (string)($row['qcresults_valuefile'] ?? '');
			$moduleid = $row['qcmodule_id'];
			$modulename = $row['module_name'];
			$cputime = $row['qcresults_cputime'] ?? '';
			$resultnameid = (int)$row['qcresultname_id'];
			
			/* get the result name */
			$sqlstringA = "select * from qc_resultnames where qcresultname_id = ?";
			$stmtA = mysqli_prepare($GLOBALS['linki'], $sqlstringA);
			mysqli_stmt_bind_param($stmtA, 'i', $resultnameid);
			$resultA = MySQLiBoundQuery($stmtA, __FILE__, __LINE__, $sqlstringA, [$resultnameid]);
			mysqli_stmt_close($stmtA);
			$rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC);
			$resultname = $rowA['qcresult_name'] ?? '';
			$resulttype = $rowA['qcresult_type'] ?? '';
			$units = $rowA['qcresult_units'] ?? '';
			$labels = $rowA['qcresult_labels'] ?? '';
			
			if ($resultname == "") { $resultname = $file; }
			
			?>
			<tr>
				<td valign="top">
					<?
					if ($moduleid != $lastmoduleid) {
						echo htmlspecialchars($modulename ?? '');
					}
					?>
				</td>
				<td valign="top" class="name">
					<?=htmlspecialchars($resultname)?>
				</td>
				<td class="value">
				<?
				if (trim($number) != "") {
					echo htmlspecialchars($number) . " <span class='tiny'>" . htmlspecialchars($units) . "</span>";
				}
				elseif (trim($text) != "") {
					switch ($resulttype) {
						case 'graph': DisplayGraph($text,$resultname,$units,$labels,$graphnum); $graphnum++; break;
						case 'histogram': DisplayHistogram($text,$resultname,$units,$labels); break;
						case 'minmax': DisplayMinMax($text,$resultname,$units,$labels); break;
					}
					//echo $text;
				}
				elseif (trim($file) != "") {
					$filepath = "$qapath/$file";
					?>
					<? if ((strpos($file, '..') === false) && is_file($filepath)) { ?>
					<img style="border: solid 1px #666666; " src="data:image/png;base64,<?=base64_encode(file_get_contents($filepath))?>">
					<? } else { ?>
					File not found
					<? }
				}
				?>
				</td>
			</tr>
			<?
			
			$lastmoduleid = $moduleid;
		}
	?>
	</table>
	
	</body>
	</html>
	<?


# ----------------------------------------------------------
# --------- NumericValues ----------------------------------
# ----------------------------------------------------------
/* the numeric values of an array of strings, as floats. Anything else is dropped */
function NumericValues($values) {
	return array_map('floatval', array_values(array_filter(array_map('trim', $values), 'is_numeric')));
}


# ----------------------------------------------------------
# --------- Differences ------------------------------------
# ----------------------------------------------------------
/* the difference between each value and the one before it (one fewer value than $values) */
function Differences($values) {
	$d = array();
	for ($i = 1; $i < count($values); $i++)
		$d[] = $values[$i] - $values[$i-1];
	return $d;
}


# ----------------------------------------------------------
# --------- ReadNumberColumn -------------------------------
# ----------------------------------------------------------
/* the first number on each line of a file. Returns an empty array if the file is missing or empty */
function ReadNumberColumn($path) {
	if (!file_exists($path))
		return array();
	$values = array();
	foreach (file($path) as $line)
		$values[] = preg_split('/\s+/', trim($line))[0];
	return NumericValues($values);
}


# ----------------------------------------------------------
# --------- ReadMinMax -------------------------------------
# ----------------------------------------------------------
/* array(min, max) from a file with two numbers. 0 is used for missing values */
function ReadMinMax($path) {
	$parts = file_exists($path) ? preg_split('/\s+/', trim(file_get_contents($path))) : array();
	return array((float)($parts[0] ?? 0), (float)($parts[1] ?? 0));
}


# ----------------------------------------------------------
# --------- PlotPoints -------------------------------------
# ----------------------------------------------------------
/* "[0, value], [1, value], ..." for a flot graph */
function PlotPoints($values) {
	$points = array();
	foreach (array_values($values) as $i => $value)
		$points[] = "[$i, " . number_format($value, 6, '.', '') . "]";
	return implode(', ', $points);
}


# ----------------------------------------------------------
# --------- DisplayGraph -----------------------------------
# ----------------------------------------------------------
function DisplayGraph($text,$resultname,$units,$label,$graphnum)	{
		//$filecontents = file($motionfile);
		
		$labels = explode(',',$label);
		$lines = explode("\n",$text);
		
		$i = 0;
		$maxx = $maxy = $maxz = $maxpitch = $maxroll = $maxyaw = 0.0;
		
		$numcols = 0;
		$j = 0;
		$col = array();
		$col2 = array();
		$mins = $maxs = $stdevs = $ranges = array();
		$opts = array();
		foreach ($lines as $line) {
			$line = trim($line);
			if ($line == "") {
				continue;
			}
			$parts = preg_split('/\s+/', $line);
			/* rows can have differing column counts, so use the widest row */
			$numcols = max($numcols, count($parts));
			for ($i=0;$i<count($parts);$i++) {
				$v = (float)$parts[$i]; /* non-numeric text would be a TypeError in number_format() on PHP 8 */
				$col[$i][] = "[$j, " . number_format($v,5,'.','') . "]";
				$col2[$i][] = $v;
			}
			$j++;
		}
		
		//PrintVariable($col,'Col');
		
		for ($i=0;$i<$numcols;$i++) {
			$values = $col2[$i] ?? array();
			$mins[$i] = (count($values) > 0) ? min($values) : 0;
			$maxs[$i] = (count($values) > 0) ? max($values) : 0;
			$stdevs[$i] = StdDev($values);
			$ranges[$i] = $mins[$i] + $maxs[$i];
		}
		
		//print_r($mins);
		//print_r($maxs);
		//print_r($stdevs);
		//print_r($ranges);
	?>

	<script id="source" language="javascript" type="text/javascript">
		$(function () {
			<? for ($i=0;$i<$numcols;$i++) { ?>
			var col<?=$i?> = [<? echo implode(', ',$col[$i] ?? array()); ?>];
			<?
				/* json_encode the label so a quote in a label or unit can't break out of the JS string */
				$opts[$i] = "{ label: " . json_encode(($labels[$i] ?? "col $i") . " ($units)", JSON_HEX_TAG | JSON_HEX_AMP | JSON_PARTIAL_OUTPUT_ON_ERROR) . ", data: col$i }";
			} ?>
			$.plot($("#movementgraph<?=$graphnum?>"), [ <?=implode(', ',$opts);?> ]);
		});
	</script>

	<table>
		<tr>
			<td align="center">
				<b><?=htmlspecialchars($resultname)?></b>
				<div id="movementgraph<?=$graphnum?>" style="width:600px;height:180px;"></div>
			</td>
			<td>
				<table style="font-size:10pt">
					<tr style="font-weight: bold">
						<td align="center"></td>
						<td align="center">Range <span style="font-weight: normal; font-size: 8pt; color: gray"><?=htmlspecialchars($units)?></span></td>
						<td align="center">Total <span style="font-weight: normal; font-size: 8pt; color: gray"><?=htmlspecialchars($units)?></span></td>
					</tr>
					<?
					for ($i=0;$i<$numcols;$i++) {
					?>
					<tr>
						<td><b><?=htmlspecialchars($labels[$i] ?? "col $i")?></b></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><?=number_format($mins[$i],2)?> &emsp;<?=number_format($maxs[$i],2)?></td>
						<td style="background-color:#EFEFEF; padding: 3px 10px"><b><?=number_format($ranges[$i],2)?></b> &plusmn;<?=number_format($stdevs[$i],2)?></td>
					</tr>
					<?
					}
					?>
				</table>
			</td>
		</tr>
	</table>
	<?
}


# ----------------------------------------------------------
# --------- DisplayHistogram -------------------------------
# ----------------------------------------------------------
function DisplayHistogram($text,$resultname,$units,$label) {
}


# ----------------------------------------------------------
# --------- DisplayMinMax ----------------------------------
# ----------------------------------------------------------
function DisplayMinMax($text,$resultname,$units,$label) {
	$parts = preg_split('/\s+/', trim($text));
	$min = (float)($parts[0] ?? 0);
	$max = (float)($parts[1] ?? 0);
	?>
		<?=number_format($min,2)?> <span class="tiny"><?=htmlspecialchars($units)?></span> - <?=number_format($max,2)?> <span class="tiny"><?=htmlspecialchars($units)?></span>
	<?
}

	
# ----------------------------------------------------------
# --------- StdDev -----------------------------------------
# ----------------------------------------------------------
function StdDev($a)
{
  //variable and initializations
  $the_standard_deviation = 0.0;
  $the_variance = 0.0;
  $the_mean = 0.0;
  $the_array_sum = array_sum($a); //sum the elements
  $number_elements = count($a); //count the number of elements
  if ($number_elements == 0) return 0.0; /* avoid DivisionByZeroError on PHP 8 */

  //calculate the mean
  $the_mean = $the_array_sum / $number_elements;

  //calculate the variance
  for ($i = 0; $i < $number_elements; $i++)
  {
    //sum the array
    $the_variance = $the_variance + ($a[$i] - $the_mean) * ($a[$i] - $the_mean);
  }

  $the_variance = $the_variance / $number_elements;

  //calculate the standard deviation
  $the_standard_deviation = pow( $the_variance, 0.5);

  //return the variance
  return $the_standard_deviation;
}
?>
