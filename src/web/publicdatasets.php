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


/* Available Datasets: lists the public datasets the current user can download from, with a summary of
   each dataset's downloads. Clicking a dataset (action=viewdownloads) lists its downloads, each fetched
   separately through publicdownload.php; there is no "download all". Read-only: datasets and downloads
   are managed on admindownloads.php. Design: doc/public-downloads.md */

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

	/* ----- setup variables ----- */
	$action = GetSafeAction(array());
	$datasetid = (int)GetVariable("datasetid");

	/* ----- determine which action to take ----- */
	if (empty($GLOBALS['cfg']['enablepublicdownloads'])) {
		Notice("Public datasets are not enabled on this NiDB site");
	}
	else {
		switch ($action) {
			case 'viewdownloads':
				DisplayDownloadList($datasetid);
				break;
			default:
				DisplayDatasetList();
		}
	}

	/* ------------------------------------ functions ------------------------------------ */

	/* -------------------------------------------- */
	/* ------- DisplayDatasetList ----------------- */
	/* -------------------------------------------- */
	/* table of the datasets the user can access, with a summary of each dataset's downloads. Users count
	   only complete downloads; admins count all of them (pending, running and failed too), matching what
	   each sees on the viewdownloads page */
	function DisplayDatasetList() {
		$isadmin = IsAdminUser();
		$accesssql = PublicDatasetAccessSQL();
		$accessparams = PublicDatasetAccessParams();
		$statussql = $isadmin ? "" : " where download_status = 'complete'";

		/* datasets with their download totals. numgrants = any grant row (makes the dataset restricted);
		   numactivegrants = grants that currently allow access. Subjects are the sum of the hand-entered
		   per-download counts (null if none were entered) */
		$sqlstring = "select d.publicdataset_id, d.dataset_name, d.dataset_owner, d.dataset_desc,
				(select count(*) from publicdataset_user pu2 where pu2.publicdataset_id = d.publicdataset_id) 'numgrants',
				(select count(*) from publicdataset_user pu3 where pu3.publicdataset_id = d.publicdataset_id and pu3.allow_access = 1 and (pu3.access_expiredate is null or pu3.access_expiredate > now())) 'numactivegrants',
				coalesce(s.numdownloads, 0) 'numdownloads', s.numsubjects, coalesce(s.compressed, 0) 'compressed', coalesce(s.uncompressed, 0) 'uncompressed'
			from public_datasets d
			left join (select publicdataset_id, count(*) 'numdownloads', sum(num_subjects) 'numsubjects', sum(compressed_size) 'compressed', sum(uncompressed_size) 'uncompressed' from public_downloads$statussql group by publicdataset_id) s on s.publicdataset_id = d.publicdataset_id
			where $accesssql order by d.dataset_name";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', ...$accessparams);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $accessparams);
		mysqli_stmt_close($stmt);
		$datasets = array();
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$datasets[] = $row;
		}

		?>
		<div class="ui container">
			<? if ($isadmin) { ?>
			<div style="text-align: right"><a href="admindownloads.php"><i class="cog icon"></i>Manage datasets</a></div>
			<? } ?>
			<h2 class="ui header">
				Available Datasets
				<div class="sub header">Datasets shared on this NiDB site that are available to you. Click a dataset to see its downloads</div>
			</h2>
		<?

		if (count($datasets) == 0) {
			?>
			<div class="ui message">There are no datasets available to you</div>
			</div>
			<?
			return;
		}
		?>
			<table class="ui celled selectable table">
				<thead>
					<tr>
						<th>Dataset</th>
						<th>Description</th>
						<th>Access</th>
						<th class="right aligned">Downloads</th>
						<th class="right aligned">Subjects</th>
						<th class="right aligned">Size <span class="ui small grey text">(zipped / unzipped)</span></th>
					</tr>
				</thead>
				<tbody>
				<?
				foreach ($datasets as $ds) {
					$datasetid = (int)$ds['publicdataset_id'];
					$numdownloads = (int)$ds['numdownloads'];
					$compressed = (int)$ds['compressed'];
					$uncompressed = (int)$ds['uncompressed'];
					$desc = trim((string)($ds['dataset_desc'] ?? ''));
					?>
					<tr>
						<td>
							<a href="publicdatasets.php?action=viewdownloads&datasetid=<?=$datasetid?>"><b><?=htmlspecialchars($ds['dataset_name'] ?? '')?></b></a>
							<? if (trim($ds['dataset_owner'] ?? '') != '') { ?>
							<br><span class="ui small grey text">Owner <?=htmlspecialchars($ds['dataset_owner'])?></span>
							<? } ?>
						</td>
						<? if ($desc != '') { ?>
						<td class="datasetdesc" style="cursor: pointer" title="Click to show the full description">
							<?=htmlspecialchars(ShortenText($desc, 80))?>
							<div class="ui wide popup" style="max-height: 400px; overflow-y: auto"><?=nl2br(htmlspecialchars($desc))?></div>
						</td>
						<? } else { ?>
						<td></td>
						<? } ?>
						<td><? DisplayAccessLabel((int)$ds['numgrants'], (int)$ds['numactivegrants'], $isadmin); ?></td>
						<td class="right aligned"><?=number_format($numdownloads)?></td>
						<td class="right aligned"><?=($ds['numsubjects'] !== null) ? number_format((int)$ds['numsubjects']) : '<span class="ui grey text">-</span>'?></td>
						<td class="right aligned" style="white-space: nowrap">
							<? if ($numdownloads > 0) { ?>
							<?=HumanReadableFilesize($compressed)?> / <?=HumanReadableFilesize($uncompressed)?>
							<? } else { ?>
							<span class="ui grey text">-</span>
							<? } ?>
						</td>
					</tr>
					<?
				}
				?>
				</tbody>
			</table>
		</div>
		<script>
			$(document).ready(function() {
				/* clicking a description cell shows the full description */
				$('td.datasetdesc').each(function() {
					$(this).popup({ popup : $(this).find('.ui.popup'), on : 'click', position : 'bottom left' });
				});
			});
		</script>
		<?
	}


	/* -------------------------------------------- */
	/* ------- ShortenText ------------------------ */
	/* -------------------------------------------- */
	/* the first line of $text, cut to at most $len characters (on a word boundary where possible), with
	   an ellipsis if anything was dropped */
	function ShortenText($text, $len) {
		$text = trim((string)$text);
		$first = trim(preg_split('/\R/', $text, 2)[0]);
		$mb = function_exists('mb_strlen');
		$strlen = function($s) use ($mb) { return $mb ? mb_strlen($s) : strlen($s); };
		$substr = function($s, $start, $l) use ($mb) { return $mb ? mb_substr($s, $start, $l) : substr($s, $start, $l); };

		if ($strlen($first) > $len) {
			$cut = $substr($first, 0, $len);
			$space = strrpos($cut, ' ');
			if (($space !== false) && ($space > ($len / 2)))
				$cut = substr($cut, 0, $space);
			return rtrim($cut, " .,;:") . "...";
		}
		return ($first == $text) ? $first : "$first...";
	}


	/* -------------------------------------------- */
	/* ------- DisplayDownloadList ---------------- */
	/* -------------------------------------------- */
	/* one dataset's details and downloads. Users see only complete downloads; admins also see pending,
	   running and failed ones, with their status. A dataset the user can't access is reported the same
	   as one that doesn't exist */
	function DisplayDownloadList($datasetid) {
		$isadmin = IsAdminUser();
		$accesssql = PublicDatasetAccessSQL();
		$accessparams = PublicDatasetAccessParams();
		$params = array_merge(array((int)$datasetid), $accessparams);

		$sqlstring = "select d.publicdataset_id, d.dataset_name, d.dataset_owner, d.dataset_desc,
				(select count(*) from publicdataset_user pu2 where pu2.publicdataset_id = d.publicdataset_id) 'numgrants',
				(select count(*) from publicdataset_user pu3 where pu3.publicdataset_id = d.publicdataset_id and pu3.allow_access = 1 and (pu3.access_expiredate is null or pu3.access_expiredate > now())) 'numactivegrants'
			from public_datasets d where d.publicdataset_id = ? and $accesssql";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'iii', ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);
		$ds = mysqli_fetch_array($result, MYSQLI_ASSOC);

		if (!$ds) {
			?>
			<div class="ui container">
				<a href="publicdatasets.php"><i class="arrow left icon"></i>Available Datasets</a>
				<div class="ui message">This dataset does not exist or is not available to you</div>
			</div>
			<?
			return;
		}

		$sqlstring = "select * from public_downloads where publicdataset_id = ?" . ($isadmin ? "" : " and download_status = 'complete'") . " order by download_name";
		$params = array((int)$datasetid);
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);
		$dsdownloads = array();
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$dsdownloads[] = $row;
		}

		?>
		<div class="ui container">
			<div style="display: flex; justify-content: space-between">
				<a href="publicdatasets.php"><i class="arrow left icon"></i>Available Datasets</a>
				<? if ($isadmin) { ?>
				<a href="admindownloads.php"><i class="cog icon"></i>Manage datasets</a>
				<? } ?>
			</div>
			<h2 class="ui header">
				<i class="database icon"></i>
				<div class="content">
					<?=htmlspecialchars($ds['dataset_name'] ?? '')?>
					<div class="sub header">
						<? if (trim($ds['dataset_owner'] ?? '') != '') { ?>
						Owner <?=htmlspecialchars($ds['dataset_owner'])?>
						&nbsp;
						<? } ?>
						<? DisplayAccessLabel((int)$ds['numgrants'], (int)$ds['numactivegrants'], $isadmin); ?>
					</div>
				</div>
			</h2>
			<? if (trim($ds['dataset_desc'] ?? '') != '') { ?>
			<p><?=nl2br(htmlspecialchars($ds['dataset_desc']))?></p>
			<? } ?>

			<? if (count($dsdownloads) == 0) { ?>
				<div class="ui message">No downloads are available in this dataset yet</div>
			<? } else { ?>
			<p>Each download is downloaded separately</p>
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
				/* totals for the summary footer. A download with no uncompressed size counts its compressed size toward the unzipped total */
				$totalcompressed = 0;
				$totaluncompressed = 0;
				$totalsubjects = null;
				foreach ($dsdownloads as $dl) {
					$dlid = (int)$dl['publicdownload_id'];
					$status = (string)($dl['download_status'] ?? '');
					$compressed = (int)($dl['compressed_size'] ?? 0);
					$uncompressed = (int)($dl['uncompressed_size'] ?? 0);
					$totalcompressed += $compressed;
					$totaluncompressed += ($uncompressed > 0) ? $uncompressed : $compressed;
					if (($dl['num_subjects'] ?? null) !== null) $totalsubjects = ($totalsubjects ?? 0) + (int)$dl['num_subjects'];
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
						<td style="white-space: nowrap">
							<!-- subject count, with every object count in the info icon's popup -->
							<? if (($dl['num_subjects'] ?? null) !== null) { echo number_format((int)$dl['num_subjects']) . " subjects"; } ?>
							<? if (count($counts) > 0) { ?>
							<i class="grey info circle icon downloadcounts" data-html="<?=htmlspecialchars(implode("<br>", array_map('htmlspecialchars', $counts)), ENT_QUOTES)?>" data-variation="small" data-position="left center"></i>
							<? } ?>
						</td>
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
				<tfoot>
					<tr>
						<? $numdl = count($dsdownloads); ?>
						<th><b><?=number_format($numdl)?> <?=($numdl == 1) ? "download" : "downloads"?></b></th>
						<th></th>
						<th style="white-space: nowrap">
							<? if ($totalcompressed > 0) { ?>
								<b><?=HumanReadableFilesize($totalcompressed)?></b>
								<? if ($totaluncompressed != $totalcompressed) { ?><br><span class="ui small grey text"><?=HumanReadableFilesize($totaluncompressed)?> unzipped</span><? } ?>
							<? } ?>
						</th>
						<th style="white-space: nowrap"><? if ($totalsubjects !== null) { ?><b><?=number_format($totalsubjects)?> subjects</b><? } ?></th>
						<th></th>
						<th></th>
					</tr>
				</tfoot>
			</table>
			<script>
				$(document).ready(function() {
					$('.downloadcounts').popup({ hoverable: false });
				});
			</script>
			<? } ?>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayAccessLabel ----------------- */
	/* -------------------------------------------- */
	/* who can access a dataset: all users (no grants) or only granted users. Admins also see how many
	   users currently have access; other users never see who else was granted */
	function DisplayAccessLabel($numgrants, $numactivegrants, $isadmin) {
		if ($numgrants > 0) {
			$text = "Restricted";
			if ($isadmin)
				$text .= " (" . number_format($numactivegrants) . " " . (($numactivegrants == 1) ? "user" : "users") . ")";
			?><span class="ui small orange basic label" title="Only users who have been granted access can download from this dataset"><?=$text?></span><?
		}
		else {
			?><span class="ui small green basic label" title="Any logged-in user can download from this dataset">All users</span><?
		}
	}
?>

<? include("footer.php") ?>
