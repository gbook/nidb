<?
 // ------------------------------------------------------------------------------
 // NiDB publicdatasets.php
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


/* Available Datasets: lists the public datasets the current user can download from, with each
   dataset's downloads underneath. Each download is fetched separately through publicdownload.php;
   there is no "download all". Read-only: datasets and downloads are managed on admindownloads.php.
   Design: doc/public-downloads.md */

	define("LEGIT_REQUEST", true);

	session_start();
?>

<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB - Available Datasets</title>
	</head>

<body>
	<div id="wrapper">
<?
	require "functions.php";
	require "includes_php.php";
	require "includes_html.php";
	require "menu.php";

	if (empty($GLOBALS['cfg']['enablepublicdownloads'])) {
		Notice("Public datasets are not enabled on this NiDB site");
	}
	else {
		DisplayDatasetList();
	}

	/* ------------------------------------ functions ------------------------------------ */

	/* -------------------------------------------- */
	/* ------- DisplayDatasetList ----------------- */
	/* -------------------------------------------- */
	/* datasets the user can access, each with its downloads. Users see only complete downloads; admins
	   also see pending, running and failed ones, with their status */
	function DisplayDatasetList() {
		$isadmin = IsAdminUser();
		$accesssql = PublicDatasetAccessSQL();
		$accessparams = PublicDatasetAccessParams();

		/* datasets, with the number of access grants (any grant makes the dataset restricted) */
		$sqlstring = "select d.publicdataset_id, d.dataset_name, d.dataset_owner, d.dataset_desc, (select count(*) from publicdataset_user pu2 where pu2.publicdataset_id = d.publicdataset_id) 'numgrants' from public_datasets d where $accesssql order by d.dataset_name";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', ...$accessparams);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $accessparams);
		mysqli_stmt_close($stmt);
		$datasets = array();
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$datasets[(int)$row['publicdataset_id']] = $row;
		}

		/* downloads in those datasets, in one query, grouped by dataset below */
		$sqlstring = "select dl.* from public_downloads dl join public_datasets d on d.publicdataset_id = dl.publicdataset_id where $accesssql" . ($isadmin ? "" : " and dl.download_status = 'complete'") . " order by dl.download_name";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', ...$accessparams);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $accessparams);
		mysqli_stmt_close($stmt);
		$downloads = array();
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$downloads[(int)$row['publicdataset_id']][] = $row;
		}

		?>
		<div class="ui container">
			<h2 class="ui header">
				Available Datasets
				<div class="sub header">Datasets shared on this NiDB site that are available to you. Each download is downloaded separately</div>
			</h2>
			<? if ($isadmin) { ?>
			<a class="ui primary button" href="admindownloads.php"><i class="cog icon"></i> Manage datasets</a>
			<br><br>
			<? } ?>
		<?

		if (count($datasets) == 0) {
			?>
			<div class="ui message">There are no datasets available to you</div>
			</div>
			<?
			return;
		}

		foreach ($datasets as $datasetid => $ds) {
			$dsdownloads = $downloads[$datasetid] ?? array();
			?>
			<div class="ui segment">
				<h3 class="ui header">
					<i class="database icon"></i>
					<div class="content">
						<?=htmlspecialchars($ds['dataset_name'] ?? '')?>
						<div class="sub header">
							Owner <?=htmlspecialchars($ds['dataset_owner'] ?? '')?>
							&nbsp;
							<? if ((int)$ds['numgrants'] > 0) { ?>
								<span class="ui small orange basic label" title="Only users who have been granted access can download from this dataset">Restricted access</span>
							<? } else { ?>
								<span class="ui small green basic label" title="Any logged-in user can download from this dataset">All users</span>
							<? } ?>
						</div>
					</div>
				</h3>
				<? if (trim($ds['dataset_desc'] ?? '') != '') { ?>
				<p><?=nl2br(htmlspecialchars($ds['dataset_desc']))?></p>
				<? } ?>

				<? if (count($dsdownloads) == 0) { ?>
					<div class="ui grey text">No downloads are available in this dataset yet</div>
				<? } else { ?>
				<table class="ui very compact celled table">
					<thead>
						<tr>
							<th>Download</th>
							<th>Format</th>
							<th>Size</th>
							<th>Contents</th>
							<th>Created</th>
							<th></th>
						</tr>
					</thead>
					<tbody>
					<?
					foreach ($dsdownloads as $dl) {
						$dlid = (int)$dl['publicdownload_id'];
						$status = (string)($dl['download_status'] ?? '');
						$compressed = (int)($dl['compressed_size'] ?? 0);
						$uncompressed = (int)($dl['uncompressed_size'] ?? 0);
						$createdate = (string)($dl['download_createdate'] ?? '');
						$createstr = ($createdate != '') ? date('M j, Y', strtotime($createdate)) : '';

						/* hand-entered counts; only the ones that were filled in */
						$counts = array();
						foreach (array('num_subjects' => 'subjects', 'num_studies' => 'studies', 'num_series' => 'series', 'num_observations' => 'observations', 'num_interventions' => 'interventions', 'num_analysis' => 'analyses', 'num_pipelines' => 'pipelines', 'num_experiments' => 'experiments') as $col => $label) {
							if (($dl[$col] ?? null) !== null) {
								$counts[] = number_format((int)$dl[$col]) . " $label";
							}
						}
						?>
						<tr>
							<td>
								<b><?=htmlspecialchars($dl['download_name'] ?? '')?></b>
								<? if (trim($dl['download_desc'] ?? '') != '') { ?>
								<br><span class="ui small text"><?=nl2br(htmlspecialchars($dl['download_desc']))?></span>
								<? } ?>
							</td>
							<td><?=htmlspecialchars($dl['download_format'] ?? '')?></td>
							<td style="white-space: nowrap">
								<? if ($compressed > 0) { ?>
									<?=HumanReadableFilesize($compressed)?>
									<? if (($uncompressed > 0) && ($uncompressed != $compressed)) { ?>
									<br><span class="ui small grey text"><?=HumanReadableFilesize($uncompressed)?> unzipped</span>
									<? } ?>
								<? } ?>
							</td>
							<td><?=implode("<br>", $counts)?></td>
							<td style="white-space: nowrap"><?=$createstr?></td>
							<td style="white-space: nowrap">
								<? if ($status == "complete") { ?>
									<a class="ui small primary button" href="publicdownload.php?id=<?=$dlid?>"><i class="download icon"></i> Download</a>
								<? } elseif ($status == "error") { ?>
									<span class="ui small red label">Error</span>
								<? } else { ?>
									<span class="ui small grey label"><?=htmlspecialchars(ucfirst($status))?></span>
								<? } ?>
							</td>
						</tr>
						<?
					}
					?>
					</tbody>
				</table>
				<? } ?>
			</div>
			<?
		}
		?>
		</div>
		<?
	}
?>

<? include("footer.php") ?>
