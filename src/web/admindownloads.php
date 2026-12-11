<?
 // ------------------------------------------------------------------------------
 // NiDB admindownloads.php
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


/* Manage public datasets and their downloads. Admins and site admins only; any admin can manage any
   dataset. Users see the datasets on publicdatasets.php (Available Datasets) and download through
   publicdownload.php. Design: doc/public-downloads.md */

	define("LEGIT_REQUEST", true);

	session_start();
	ob_start(); /* buffer output for POST/Redirect/GET (see functions.php RedirectTo/ShowFlashMessage) */
?>

<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB - Manage Public Datasets</title>
	</head>

<body>
	<div id="wrapper">
<?
	require "functions.php";
	require "includes_php.php";
	require "includes_html.php";
	require "menu.php";

	if (!IsAdminUser()) {
		Error("This account does not have permissions to view this page");
	}
	/* an upload larger than post_max_size arrives with an empty $_POST (no action, no CSRF token), so
	   say why instead of showing a generic "could not be verified" error */
	elseif ((($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') && empty($_POST) && ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0)) {
		Error("The upload is larger than this server allows (" . htmlspecialchars(MaxUploadSizeString()) . "). For a larger file, copy it into <code>" . htmlspecialchars($GLOBALS['cfg']['downloaddir'] ?? '') . "</code> on the server and add it from there. Nothing was added");
		DisplayDatasetList();
	}
	else {
		/* ----- setup variables ----- */
		/* mutating actions require a POST with this session's CSRF token */
		$action = GetSafeAction(array("adddataset", "updatedataset", "deletedataset", "adddownload", "updatedownload", "deletedownload", "addgrant", "updategrant", "deletegrant"));
		$datasetid = (int)GetVariable("datasetid");
		$datasetname = trim((string)GetVariable("datasetname"));
		$datasetdesc = (string)GetVariable("datasetdesc");
		$downloadid = (int)GetVariable("downloadid");
		$grantid = (int)GetVariable("grantid");
		$userid = (int)GetVariable("userid");
		$allow = (int)GetVariable("allow");
		$expiredate = (string)GetVariable("expiredate");
		/* download details (add and edit forms) */
		$dl = array(
			'name' => trim((string)GetVariable("downloadname")),
			'desc' => (string)GetVariable("downloaddesc"),
			'format' => (string)GetVariable("downloadformat"),
			'source' => (string)GetVariable("source"),
			'serverpath' => trim((string)GetVariable("serverpath")),
			'counts' => array(),
		);
		foreach (array_keys(DownloadCountFields()) as $col) {
			$dl['counts'][$col] = GetVariable($col);
		}

		/* determine action */
		switch ($action) {
			case "adddatasetform":
				DisplayDatasetForm("add", 0);
				break;
			case "editdatasetform":
				DisplayDatasetForm("edit", $datasetid);
				break;
			case "viewdataset":
				DisplayDataset($datasetid);
				break;
			case "readsquirrel":
				ReadSquirrelRespond($dl['serverpath']);
				break;
			case "adddownloadform":
				DisplayDownloadForm("add", $datasetid, 0);
				break;
			case "editdownloadform":
				DisplayDownloadForm("edit", 0, $downloadid);
				break;
			case "adddownload":
				ob_start();
				AddDownload($datasetid, $dl);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admindownloads.php?action=viewdataset&datasetid=$datasetid");
				break;
			case "updatedownload":
				ob_start();
				/* returns the dataset the download is in afterwards (it may have been moved), or 0 */
				$datasetid = UpdateDownload($downloadid, $datasetid, $dl);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo(($datasetid > 0) ? "admindownloads.php?action=viewdataset&datasetid=$datasetid" : "admindownloads.php");
				break;
			case "deletedownload":
				ob_start();
				$datasetid = DeleteDownload($downloadid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo(($datasetid > 0) ? "admindownloads.php?action=viewdataset&datasetid=$datasetid" : "admindownloads.php");
				break;
			/* mutating actions use POST/Redirect/GET so a refresh/Back doesn't re-submit */
			case "adddataset":
				ob_start();
				AddDataset($datasetname, $datasetdesc);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admindownloads.php");
				break;
			case "updatedataset":
				ob_start();
				UpdateDataset($datasetid, $datasetname, $datasetdesc);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admindownloads.php");
				break;
			case "deletedataset":
				ob_start();
				DeleteDataset($datasetid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admindownloads.php");
				break;
			case "addgrant":
				ob_start();
				AddGrant($datasetid, $userid, $expiredate);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admindownloads.php?action=viewdataset&datasetid=$datasetid");
				break;
			case "updategrant":
				ob_start();
				$datasetid = UpdateGrant($grantid, $allow, $expiredate);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo(($datasetid > 0) ? "admindownloads.php?action=viewdataset&datasetid=$datasetid" : "admindownloads.php");
				break;
			case "deletegrant":
				ob_start();
				$datasetid = DeleteGrant($grantid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo(($datasetid > 0) ? "admindownloads.php?action=viewdataset&datasetid=$datasetid" : "admindownloads.php");
				break;
			default:
				DisplayDatasetList();
		}
	}


	/* ------------------------------------ functions ------------------------------------ */

	/* -------------------------------------------- */
	/* ------- GetDataset ------------------------- */
	/* -------------------------------------------- */
	/* the public_datasets row, or null if it doesn't exist */
	function GetDataset($datasetid) {
		$datasetid = (int)$datasetid;
		if ($datasetid < 1) return null;

		$sqlstring = "select * from public_datasets where publicdataset_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $datasetid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$datasetid]);
		mysqli_stmt_close($stmt);
		$row = $result ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		return $row ?: null;
	}


	/* -------------------------------------------- */
	/* ------- DatasetNameError ------------------- */
	/* -------------------------------------------- */
	/* "" if the name can be used for this dataset, otherwise the reason it can't. Names must be unique
	   (case-insensitive) so datasets can be told apart in lists and dropdowns. $datasetid is the dataset
	   being edited, or 0 for a new one */
	function DatasetNameError($datasetname, $datasetid) {
		if ($datasetname == "")
			return "The dataset name is required";
		if (mb_strlen($datasetname) > 255)
			return "The dataset name must be 255 characters or fewer";

		$datasetid = (int)$datasetid;
		$sqlstring = "select publicdataset_id from public_datasets where lower(dataset_name) = lower(?) and publicdataset_id <> ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'si', $datasetname, $datasetid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$datasetname, $datasetid]);
		$exists = ($result && (mysqli_num_rows($result) > 0));
		mysqli_stmt_close($stmt);
		if ($exists)
			return "A dataset named [" . htmlspecialchars($datasetname) . "] already exists";

		return "";
	}


	/* -------------------------------------------- */
	/* ------- AddDataset ------------------------- */
	/* -------------------------------------------- */
	function AddDataset($datasetname, $datasetdesc) {
		$err = DatasetNameError($datasetname, 0);
		if ($err != "") {
			Error("$err. Dataset not created");
			return;
		}

		$owner = (string)($GLOBALS['username'] ?? '');
		$sqlstring = "insert into public_datasets (dataset_name, dataset_owner, dataset_desc) values (?, ?, ?)";
		$params = [$datasetname, $owner, $datasetdesc];
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'sss', ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);

		Notice("Dataset <b>" . htmlspecialchars($datasetname) . "</b> created", "Created");
	}


	/* -------------------------------------------- */
	/* ------- UpdateDataset ---------------------- */
	/* -------------------------------------------- */
	/* changes the name and description. The owner is the record of who created the dataset, so it is
	   not changed */
	function UpdateDataset($datasetid, $datasetname, $datasetdesc) {
		$datasetid = (int)$datasetid;
		if (GetDataset($datasetid) === null) {
			Error("Dataset not found");
			return;
		}

		$err = DatasetNameError($datasetname, $datasetid);
		if ($err != "") {
			Error("$err. Dataset not updated");
			return;
		}

		$sqlstring = "update public_datasets set dataset_name = ?, dataset_desc = ? where publicdataset_id = ?";
		$params = [$datasetname, $datasetdesc, $datasetid];
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ssi', ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);

		Notice("Dataset <b>" . htmlspecialchars($datasetname) . "</b> updated", "Updated");
	}


	/* -------------------------------------------- */
	/* ------- DeleteDataset ---------------------- */
	/* -------------------------------------------- */
	/* only an empty dataset can be deleted. Its access grants are deleted with it */
	function DeleteDataset($datasetid) {
		$datasetid = (int)$datasetid;
		$ds = GetDataset($datasetid);
		if ($ds === null) {
			Error("Dataset not found");
			return;
		}

		$sqlstring = "select count(*) 'count' from public_downloads where publicdataset_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $datasetid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$datasetid]);
		$row = $result ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);
		$numdownloads = (int)($row['count'] ?? 0);
		if ($numdownloads > 0) {
			Error("Dataset <b>" . htmlspecialchars($ds['dataset_name'] ?? '') . "</b> still contains $numdownloads download" . (($numdownloads == 1) ? "" : "s") . ". Delete or move the downloads first. Dataset not deleted");
			return;
		}

		$sqlstring = "delete from publicdataset_user where publicdataset_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $datasetid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$datasetid]);
		mysqli_stmt_close($stmt);

		$sqlstring = "delete from public_datasets where publicdataset_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $datasetid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$datasetid]);
		mysqli_stmt_close($stmt);

		Notice("Dataset <b>" . htmlspecialchars($ds['dataset_name'] ?? '') . "</b> deleted", "Deleted");
	}


	/* -------------------------------------------- */
	/* ------- DisplayDatasetForm ----------------- */
	/* -------------------------------------------- */
	function DisplayDatasetForm($type, $datasetid) {
		if ($type == "edit") {
			$ds = GetDataset($datasetid);
			if ($ds === null) {
				Error("Dataset not found");
				DisplayDatasetList();
				return;
			}
			$name = $ds['dataset_name'] ?? '';
			$desc = $ds['dataset_desc'] ?? '';
			$owner = $ds['dataset_owner'] ?? '';
			$formaction = "updatedataset";
			$title = "Edit dataset";
			$submitlabel = "Update";
		}
		else {
			$name = "";
			$desc = "";
			$owner = (string)($GLOBALS['username'] ?? '');
			$formaction = "adddataset";
			$title = "New dataset";
			$submitlabel = "Create";
		}
		?>
		<div class="ui text container">
			<h2 class="ui header"><?=$title?></h2>
			<form method="post" action="admindownloads.php" class="ui form">
				<?=CSRFTokenField()?>
				<input type="hidden" name="action" value="<?=$formaction?>">
				<input type="hidden" name="datasetid" value="<?=(int)$datasetid?>">
				<div class="required field">
					<label>Name</label>
					<input type="text" name="datasetname" maxlength="255" required value="<?=htmlspecialchars($name)?>">
				</div>
				<div class="field">
					<label>Description</label>
					<textarea name="datasetdesc" rows="6"><?=htmlspecialchars($desc)?></textarea>
				</div>
				<div class="field">
					<label>Owner</label>
					<?=htmlspecialchars($owner)?>
				</div>
				<button type="submit" class="ui primary button"><?=$submitlabel?></button>
				<a href="admindownloads.php" class="ui button">Cancel</a>
			</form>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayDatasetList ----------------- */
	/* -------------------------------------------- */
	function DisplayDatasetList() {
		ShowFlashMessage(); /* show any message from a mutating action that redirected here (PRG) */

		/* datasets, with their number of downloads and access grants */
		$sqlstring = "select d.*, (select count(*) from public_downloads dl where dl.publicdataset_id = d.publicdataset_id) 'numdownloads', (select count(*) from publicdataset_user pu where pu.publicdataset_id = d.publicdataset_id) 'numgrants' from public_datasets d order by d.dataset_name";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		if (is_array($result)) $result = null; /* query error (already displayed) */
		?>
		<div class="ui container">
			<h2 class="ui header">
				Manage Public Datasets
				<div class="sub header">Datasets and their downloads, shown to users on the <a href="publicdatasets.php">Available Datasets</a> page</div>
			</h2>

			<? if (empty($GLOBALS['cfg']['enablepublicdownloads'])) { ?>
			<div class="ui warning message">
				Public downloads are turned off (<code>enablepublicdownloads</code> in the NiDB settings). Datasets can be managed here, but users can't see or download them
			</div>
			<? } ?>

			<a href="admindownloads.php?action=adddatasetform" class="ui primary button"><i class="plus icon"></i> New dataset</a>
			<br><br>

			<table class="ui celled table">
				<thead>
					<tr>
						<th>Name</th>
						<th>Owner</th>
						<th>Downloads</th>
						<th>Access</th>
						<th></th>
					</tr>
				</thead>
				<tbody>
				<?
				$numrows = 0;
				while ($result && ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))) {
					$numrows++;
					$id = (int)$row['publicdataset_id'];
					$name = $row['dataset_name'] ?? '';
					$desc = trim($row['dataset_desc'] ?? '');
					$numdownloads = (int)$row['numdownloads'];
					$numgrants = (int)$row['numgrants'];
					?>
					<tr>
						<td>
							<a href="admindownloads.php?action=viewdataset&datasetid=<?=$id?>"><b><?=htmlspecialchars($name)?></b></a>
							<? if ($desc != '') { ?><br><span class="ui small grey text"><?=nl2br(htmlspecialchars($desc))?></span><? } ?>
						</td>
						<td><?=htmlspecialchars($row['dataset_owner'] ?? '')?></td>
						<td><?=$numdownloads?></td>
						<td>
							<? if ($numgrants > 0) { ?>
								<span class="ui small orange basic label">Restricted</span> <?=$numgrants?> user<?=($numgrants == 1) ? "" : "s"?>
							<? } else { ?>
								<span class="ui small green basic label">All users</span>
							<? } ?>
						</td>
						<td class="collapsing">
							<!-- actions menu. Delete is a POST, so its menu item confirms and submits the hidden form below -->
							<div class="ui small basic icon dropdown button datasetactions" aria-label="Actions">
								<i class="cog icon"></i>
								<i class="dropdown icon"></i>
								<div class="left menu">
									<a class="item" href="admindownloads.php?action=viewdataset&datasetid=<?=$id?>"><i class="folder open icon"></i> Downloads</a>
									<a class="item" href="admindownloads.php?action=editdatasetform&datasetid=<?=$id?>"><i class="edit icon"></i> Edit</a>
									<div class="divider"></div>
									<? if ($numdownloads > 0) { ?>
									<div class="disabled item" title="Delete or move this dataset's downloads before deleting it"><i class="trash icon"></i> Delete</div>
									<? } else { ?>
									<div class="item" style="color: #db2828" onclick="if (confirm(<?=htmlspecialchars(json_encode("Delete the dataset [$name]?"), ENT_QUOTES)?>)) document.getElementById('deletedataset<?=$id?>').submit();"><i class="trash icon"></i> Delete</div>
									<? } ?>
								</div>
							</div>
							<? if ($numdownloads == 0) { ?>
							<form method="post" action="admindownloads.php" id="deletedataset<?=$id?>" style="display: none">
								<?=CSRFTokenField()?>
								<input type="hidden" name="action" value="deletedataset">
								<input type="hidden" name="datasetid" value="<?=$id?>">
							</form>
							<? } ?>
						</td>
					</tr>
					<?
				}
				if ($numrows == 0) {
					?><tr><td colspan="5" class="center aligned"><span class="ui grey text">No datasets yet</span></td></tr><?
				}
				?>
				</tbody>
			</table>
		</div>
		<script>
			$(document).ready(function() {
				/* the datasets' actions menus: 'hide' so choosing an item doesn't replace the cog with the item's text */
				$('.ui.datasetactions.dropdown').dropdown({ action: 'hide' });
			});
		</script>
		<?
	}

	/* ==================================== downloads ==================================== */

	/* -------------------------------------------- */
	/* ------- DownloadCountFields ---------------- */
	/* -------------------------------------------- */
	/* the count columns of public_downloads => label. Entered on the add/edit form; when adding a
	   squirrel package the form fills them in from its squirrel.json (the admin can still change them) */
	function DownloadCountFields() {
		return array(
			'num_subjects' => 'Subjects',
			'num_studies' => 'Studies',
			'num_series' => 'Series',
			'num_observations' => 'Observations',
			'num_interventions' => 'Interventions',
			'num_analysis' => 'Analyses',
			'num_pipelines' => 'Pipelines',
			'num_experiments' => 'Experiments',
		);
	}


	/* -------------------------------------------- */
	/* ------- DownloadFormats -------------------- */
	/* -------------------------------------------- */
	/* the values of public_downloads.download_format => label */
	function DownloadFormats() {
		return array(
			'squirrel' => 'squirrel',
			'zip' => 'zip',
			'7zip' => '7-Zip',
			'othercompressed' => 'Other',
		);
	}


	/* -------------------------------------------- */
	/* ------- DetectFormat ----------------------- */
	/* -------------------------------------------- */
	/* download_format from a file name's extension */
	function DetectFormat($filename) {
		$ext = strtolower(pathinfo((string)$filename, PATHINFO_EXTENSION));
		switch ($ext) {
			case "sqrl": return "squirrel";
			case "zip": return "zip";
			case "7z": return "7zip";
			default: return "othercompressed";
		}
	}


	/* -------------------------------------------- */
	/* ------- IniBytes --------------------------- */
	/* -------------------------------------------- */
	/* a php.ini size ("512M", "2G", "100000") in bytes */
	function IniBytes($value) {
		$value = trim((string)$value);
		if ($value === "") return 0;
		$bytes = (float)$value;
		switch (strtolower(substr($value, -1))) {
			case 'g': $bytes *= 1024; /* fall through */
			case 'm': $bytes *= 1024; /* fall through */
			case 'k': $bytes *= 1024;
		}
		return (int)$bytes;
	}


	/* -------------------------------------------- */
	/* ------- MaxUploadSizeString ---------------- */
	/* -------------------------------------------- */
	/* the largest browser upload PHP accepts: the smaller of upload_max_filesize and post_max_size
	   (post_max_size 0 means no limit). Plain text */
	function MaxUploadSizeString() {
		if (!ini_get('file_uploads'))
			return "uploads are turned off in php.ini";
		$max = IniBytes(ini_get('upload_max_filesize'));
		$post = IniBytes(ini_get('post_max_size'));
		if (($post > 0) && ($post < $max))
			$max = $post;
		return str_replace('&nbsp;', ' ', HumanReadableFilesize($max));
	}


	/* -------------------------------------------- */
	/* ------- SafeDownloadFilename --------------- */
	/* -------------------------------------------- */
	/* a file name that is safe to store and serve: no directory part, only letters, digits, '.', '_'
	   and '-', no leading dot, at most 200 characters (the end, with the extension, is kept) */
	function SafeDownloadFilename($name) {
		$name = basename(str_replace('\\', '/', (string)$name));
		$name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
		$name = ltrim($name, '.');
		if (strlen($name) > 200)
			$name = substr($name, -200);
		if ($name == "")
			$name = "download";
		return $name;
	}


	/* -------------------------------------------- */
	/* ------- ArchiveContainer ------------------- */
	/* -------------------------------------------- */
	/* "zip" or "7z" from a file's first bytes, or "" for anything else. A .sqrl is normally 7z, but
	   squirrel can also write zip */
	function ArchiveContainer($path) {
		$fh = @fopen($path, 'rb');
		if ($fh === false) return "";
		$magic = (string)fread($fh, 6);
		fclose($fh);
		if (substr($magic, 0, 4) === "PK\x03\x04") return "zip";
		if ($magic === "7z\xBC\xAF\x27\x1C") return "7z";
		return "";
	}


	/* -------------------------------------------- */
	/* ------- SevenZipBinary --------------------- */
	/* -------------------------------------------- */
	/* full path of the 7-Zip command line program, or "" if it isn't installed */
	function SevenZipBinary() {
		foreach (array('/usr/bin/7za', '/usr/bin/7z', '/usr/local/bin/7za', '/usr/local/bin/7z') as $bin)
			if (is_executable($bin)) return $bin;
		return "";
	}


	/* -------------------------------------------- */
	/* ------- SevenZipList ----------------------- */
	/* -------------------------------------------- */
	/* the files in a 7z archive as path => uncompressed size (directories left out), or null if it
	   can't be listed. -pnone stops 7-Zip from waiting for a password on an encrypted archive */
	function SevenZipList($path) {
		$bin = SevenZipBinary();
		if (($bin == "") || !function_exists('exec')) return null;
		$lines = array();
		$rc = 1;
		exec(escapeshellarg($bin) . " l -slt -ba -pnone -- " . escapeshellarg($path) . " 2>/dev/null", $lines, $rc);
		if ($rc != 0) return null;

		$entries = array();
		$cur = null;
		$size = 0;
		$isdir = false;
		$lines[] = "";
		foreach ($lines as $line) {
			if (strpos($line, "Path = ") === 0) { $cur = substr($line, 7); $size = 0; $isdir = false; }
			elseif (strpos($line, "Size = ") === 0) $size = (int)substr($line, 7);
			elseif (strpos($line, "Attributes = ") === 0) $isdir = (substr($line, 13, 1) === "D");
			elseif (strpos($line, "Folder = +") === 0) $isdir = true;
			elseif ((trim($line) === "") && ($cur !== null)) {
				if (!$isdir) $entries[$cur] = $size;
				$cur = null;
			}
		}
		return $entries;
	}


	/* -------------------------------------------- */
	/* ------- SevenZipReadEntry ------------------ */
	/* -------------------------------------------- */
	/* the contents of one file at the top level of a 7z archive, or null (and $err set) if it can't be
	   read or is larger than $maxbytes. The file is extracted into a private temp directory with exec()
	   (popen() and proc_open() can be disabled on some servers), read, and the directory removed */
	function SevenZipReadEntry($path, $entry, $maxbytes, &$err) {
		$err = "";
		$bin = SevenZipBinary();
		if ($bin == "") {
			$err = "7-Zip (7za) is not installed on the server, so .sqrl (7z) packages can't be read";
			return null;
		}
		if (!function_exists('exec')) {
			$err = "PHP's exec() function is disabled on this server, so .sqrl (7z) packages can't be read";
			return null;
		}
		$tmpdir = rtrim(sys_get_temp_dir(), "/") . "/nidb-readsquirrel-" . bin2hex(random_bytes(8));
		if (!@mkdir($tmpdir, 0700)) {
			$err = "Unable to create a temp directory to read the package";
			return null;
		}

		$out = array();
		$rc = 1;
		exec(escapeshellarg($bin) . " e -bd -y -pnone -r- " . escapeshellarg("-o$tmpdir") . " -- " . escapeshellarg($path) . " " . escapeshellarg($entry) . " 2>&1", $out, $rc);
		$file = "$tmpdir/" . basename($entry);
		$data = null;
		if (($rc != 0) || !is_file($file)) {
			$err = "7-Zip was unable to extract $entry";
		}
		elseif ((int)filesize($file) > $maxbytes) {
			$err = "$entry is too large to read";
		}
		else {
			$data = file_get_contents($file);
			if ($data === false) {
				$data = null;
				$err = "Unable to read the extracted $entry";
			}
		}

		/* clean up whatever 7-Zip left behind */
		foreach ((array)@scandir($tmpdir) as $f)
			if (($f != ".") && ($f != "..")) @unlink("$tmpdir/$f");
		@rmdir($tmpdir);
		return $data;
	}


	/* -------------------------------------------- */
	/* ------- ArchiveUncompressedSize ------------ */
	/* -------------------------------------------- */
	/* total unpacked size of a zip or 7z file (including a .sqrl in either), or the file's own size
	   for anything else, or if it can't be read */
	function ArchiveUncompressedSize($path) {
		$size = (int)@filesize($path);
		$container = ArchiveContainer($path);
		if (($container == "zip") && class_exists('ZipArchive')) {
			$zip = new ZipArchive();
			if ($zip->open($path) === true) {
				$total = 0;
				for ($i = 0; $i < $zip->numFiles; $i++) {
					$stat = $zip->statIndex($i);
					$total += (int)($stat['size'] ?? 0);
				}
				$zip->close();
				return $total;
			}
		}
		elseif ($container == "7z") {
			$entries = SevenZipList($path);
			if ($entries !== null)
				return (int)array_sum($entries);
		}
		return $size;
	}


	/* -------------------------------------------- */
	/* ------- SquirrelArray ---------------------- */
	/* -------------------------------------------- */
	/* $v if it's a JSON array, otherwise an empty array */
	function SquirrelArray($v) {
		return is_array($v) ? $v : array();
	}


	/* -------------------------------------------- */
	/* ------- SquirrelCounts --------------------- */
	/* -------------------------------------------- */
	/* the DownloadCountFields() values from a decoded squirrel.json, counted the same way as
	   SqrlReader.Summarize() in scripts/sqrlreader.js. Analyses are the per-study analyses only (group
	   analyses are not counted) */
	function SquirrelCounts($json) {
		$data = (isset($json['data']) && is_array($json['data'])) ? $json['data'] : array();
		$subjects = SquirrelArray($data['subjects'] ?? null);
		if (count($subjects) == 0)
			$subjects = SquirrelArray($json['subjects'] ?? null);

		$counts = array_fill_keys(array_keys(DownloadCountFields()), 0);
		$counts['num_subjects'] = count($subjects);
		$counts['num_pipelines'] = count(SquirrelArray($json['pipelines'] ?? null));
		$counts['num_experiments'] = count(SquirrelArray($json['experiments'] ?? null));
		foreach ($subjects as $subj) {
			if (!is_array($subj)) continue;
			$counts['num_observations'] += count(SquirrelArray($subj['observations'] ?? null));
			$counts['num_interventions'] += count(SquirrelArray($subj['interventions'] ?? null));
			foreach (SquirrelArray($subj['studies'] ?? null) as $study) {
				if (!is_array($study)) continue;
				$counts['num_studies']++;
				$counts['num_series'] += count(SquirrelArray($study['series'] ?? null));
				$counts['num_analysis'] += count(SquirrelArray($study['analyses'] ?? null));
			}
		}
		return $counts;
	}


	/* -------------------------------------------- */
	/* ------- ReadSquirrelPackage ---------------- */
	/* -------------------------------------------- */
	/* reads the squirrel.json of a squirrel package (7z or zip). Returns array('counts' =>
	   SquirrelCounts(), 'uncompressed' => total unpacked size), or null with $err set (plain text) */
	function ReadSquirrelPackage($path, &$err) {
		$err = "";
		$maxjson = 268435456; /* largest squirrel.json read, the same limit as scripts/sqrlreader.js */
		$container = ArchiveContainer($path);

		if ($container == "zip") {
			if (!class_exists('ZipArchive')) {
				$err = "PHP's zip extension is not installed, so zip packages can't be read";
				return null;
			}
			$zip = new ZipArchive();
			if ($zip->open($path) !== true) {
				$err = "The file can't be opened as a zip archive";
				return null;
			}
			$uncompressed = 0;
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$stat = $zip->statIndex($i);
				$uncompressed += (int)($stat['size'] ?? 0);
			}
			$stat = $zip->statName('squirrel.json');
			if ($stat === false) {
				$zip->close();
				$err = "This is not a squirrel package (there is no squirrel.json in it)";
				return null;
			}
			if ((int)$stat['size'] > $maxjson) {
				$zip->close();
				$err = "squirrel.json is too large to read";
				return null;
			}
			$text = $zip->getFromName('squirrel.json');
			$zip->close();
			if ($text === false) {
				$err = "Unable to read squirrel.json from the package";
				return null;
			}
		}
		elseif ($container == "7z") {
			if (SevenZipBinary() == "") {
				$err = "7-Zip (7za) is not installed on the server, so .sqrl (7z) packages can't be read";
				return null;
			}
			if (!function_exists('exec')) {
				$err = "PHP's exec() function is disabled on this server, so .sqrl (7z) packages can't be read";
				return null;
			}
			$entries = SevenZipList($path);
			if ($entries === null) {
				$err = "The file can't be opened as a 7z archive";
				return null;
			}
			if (!isset($entries['squirrel.json'])) {
				$err = "This is not a squirrel package (there is no squirrel.json in it)";
				return null;
			}
			if ($entries['squirrel.json'] > $maxjson) {
				$err = "squirrel.json is too large to read";
				return null;
			}
			$uncompressed = (int)array_sum($entries);
			$text = SevenZipReadEntry($path, 'squirrel.json', $maxjson, $err);
			if ($text === null) return null;
		}
		else {
			$err = "This is not a squirrel package (it is not a 7z or zip archive)";
			return null;
		}

		$json = json_decode($text, true);
		unset($text);
		if (!is_array($json)) {
			$err = "squirrel.json in the package is not valid JSON";
			return null;
		}
		return array('counts' => SquirrelCounts($json), 'uncompressed' => $uncompressed);
	}


	/* -------------------------------------------- */
	/* ------- ReadSquirrelRespond ---------------- */
	/* -------------------------------------------- */
	/* action=readsquirrel: reads a squirrel package in [downloaddir] (the add form's "File on the
	   server") and sends its counts and sizes as JSON, then stops. Read-only, so a GET without a CSRF
	   token is fine; only admins reach it */
	function ReadSquirrelRespond($serverpath) {
		/* a fatal error (out of memory, a disabled function, ...) would otherwise be a bare HTTP 500;
		   send its message as JSON so the form can show why the package couldn't be read */
		register_shutdown_function(function() {
			$e = error_get_last();
			if (($e === null) || !in_array($e['type'], array(E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true))
				return;
			while (ob_get_level() > 0) { ob_end_clean(); }
			if (!headers_sent()) {
				http_response_code(200);
				header("Content-Type: application/json; charset=UTF-8");
				header("Cache-Control: no-store");
			}
			echo json_encode(array('success' => false, 'message' => "The server hit an error reading the package: " . $e['message']));
		});

		$response = array('success' => false, 'message' => '');
		$path = ResolveServerPath($serverpath, $err);
		if ($path == "") {
			$response['message'] = html_entity_decode(strip_tags($err), ENT_QUOTES, 'UTF-8');
		}
		else {
			/* a large package can take a while to list */
			set_time_limit(0);
			session_write_close();
			$pkg = ReadSquirrelPackage($path, $err);
			if ($pkg === null) {
				$response['message'] = $err;
			}
			else {
				clearstatcache(true, $path);
				$response = array(
					'success' => true,
					'message' => '',
					'counts' => $pkg['counts'],
					'compressed' => (int)filesize($path),
					'uncompressed' => (int)$pkg['uncompressed'],
				);
			}
		}

		while (ob_get_level() > 0) { ob_end_clean(); }
		header("Content-Type: application/json; charset=UTF-8");
		header("Cache-Control: no-store");
		echo json_encode($response);
		exit(0);
	}


	/* -------------------------------------------- */
	/* ------- ResolveServerPath ------------------ */
	/* -------------------------------------------- */
	/* the real path of an existing file inside [downloaddir], from a path relative to [downloaddir] or
	   an absolute one. Symlinks are resolved first, so a link pointing outside [downloaddir] is refused.
	   Files already under [downloaddir]/public (other downloads) are refused. Returns "" and sets $err
	   if the file can't be used */
	function ResolveServerPath($input, &$err) {
		$err = "";
		$base = realpath(rtrim(trim($GLOBALS['cfg']['downloaddir'] ?? ''), "/"));
		if (($base === false) || ($base == "/")) {
			$err = "The download directory [downloaddir] is not set or does not exist";
			return "";
		}
		$input = trim((string)$input);
		if ($input == "") {
			$err = "Enter the path of a file in the download directory";
			return "";
		}

		$candidate = (substr($input, 0, 1) == "/") ? $input : "$base/$input";
		$real = realpath($candidate);
		if (($real === false) || !is_file($real)) {
			$err = "File [" . htmlspecialchars($input) . "] not found";
			return "";
		}
		if (strpos($real, "$base/") !== 0) {
			$err = "File [" . htmlspecialchars($input) . "] is not inside the download directory <code>" . htmlspecialchars($base) . "</code>";
			return "";
		}
		if (strpos($real, "$base/public/") === 0) {
			$err = "File [" . htmlspecialchars($input) . "] already belongs to a public download";
			return "";
		}
		if (!is_readable($real)) {
			$err = "File [" . htmlspecialchars($input) . "] can't be read by the web server";
			return "";
		}
		return $real;
	}


	/* -------------------------------------------- */
	/* ------- ParseCounts ------------------------ */
	/* -------------------------------------------- */
	/* the count fields as column => int, or null when left blank. Sets $err for a value that isn't a
	   whole number of 0 or more */
	function ParseCounts($counts, &$err) {
		$err = "";
		$parsed = array();
		foreach (DownloadCountFields() as $col => $label) {
			$v = trim((string)($counts[$col] ?? ''));
			if ($v === "") {
				$parsed[$col] = null;
			}
			elseif (ctype_digit($v) && (strlen($v) <= 15)) {
				$parsed[$col] = (int)$v;
			}
			else {
				$err = "$label must be a whole number of 0 or more, or blank";
				return null;
			}
		}
		return $parsed;
	}


	/* -------------------------------------------- */
	/* ------- DownloadNameError ------------------ */
	/* -------------------------------------------- */
	function DownloadNameError($name) {
		if ($name == "")
			return "The download name is required";
		if (mb_strlen($name) > 255)
			return "The download name must be 255 characters or fewer";
		return "";
	}


	/* -------------------------------------------- */
	/* ------- GetDownload ------------------------ */
	/* -------------------------------------------- */
	/* the public_downloads row, or null if it doesn't exist */
	function GetDownload($downloadid) {
		$downloadid = (int)$downloadid;
		if ($downloadid < 1) return null;

		$sqlstring = "select * from public_downloads where publicdownload_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $downloadid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$downloadid]);
		mysqli_stmt_close($stmt);
		$row = $result ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		return $row ?: null;
	}


	/* -------------------------------------------- */
	/* ------- RemoveDownloadFiles ---------------- */
	/* -------------------------------------------- */
	/* deletes a download's file and its [downloaddir]/public/<id> directory. Returns false (with an
	   error shown) if the file exists but couldn't be deleted */
	function RemoveDownloadFiles($downloadid, $filename) {
		$path = GetPublicDownloadPath($downloadid, $filename);
		if (($path != "") && (file_exists($path) || is_link($path))) {
			if (!@unlink($path)) {
				Error("Unable to delete the file <code>" . htmlspecialchars($path) . "</code>. Check its permissions");
				return false;
			}
		}
		$dir = GetPublicDownloadDir($downloadid);
		if (($dir != "") && is_dir($dir) && !@rmdir($dir)) {
			Warning("The directory <code>" . htmlspecialchars($dir) . "</code> is not empty and was left in place");
		}
		return true;
	}


	/* -------------------------------------------- */
	/* ------- AddDownload ------------------------ */
	/* -------------------------------------------- */
	/* adds a download from an existing file: uploaded from the browser, or a file inside [downloaddir].
	   A server file is hard-linked into [downloaddir]/public/<id>/ when possible (instant, and the
	   original can then be deleted), otherwise copied. The original is never moved */
	function AddDownload($datasetid, $dl) {
		$datasetid = (int)$datasetid;
		if (GetDataset($datasetid) === null) {
			Error("Dataset not found. Download not added");
			return;
		}

		$err = DownloadNameError($dl['name']);
		if ($err == "") $counts = ParseCounts($dl['counts'], $err);
		if ($err != "") {
			Error("$err. Download not added");
			return;
		}

		/* the source file */
		if ($dl['source'] == "upload") {
			$f = $_FILES['uploadfile'] ?? null;
			$uploaderr = is_array($f) ? (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
			if (($uploaderr == UPLOAD_ERR_INI_SIZE) || ($uploaderr == UPLOAD_ERR_FORM_SIZE)) {
				Error("The file is larger than this server allows for uploads (" . htmlspecialchars(MaxUploadSizeString()) . "). Copy it into <code>" . htmlspecialchars($GLOBALS['cfg']['downloaddir'] ?? '') . "</code> on the server and add it from there. Download not added");
				return;
			}
			if ($uploaderr == UPLOAD_ERR_NO_FILE) {
				Error("No file was chosen. Download not added");
				return;
			}
			if (($uploaderr != UPLOAD_ERR_OK) || !is_uploaded_file($f['tmp_name'])) {
				Error("The upload failed (error $uploaderr). Download not added");
				return;
			}
			$srcpath = $f['tmp_name'];
			$origname = (string)$f['name'];
		}
		elseif ($dl['source'] == "server") {
			$srcpath = ResolveServerPath($dl['serverpath'], $err);
			if ($srcpath == "") {
				Error("$err. Download not added");
				return;
			}
			$origname = basename($srcpath);
		}
		else {
			Error("Choose where the file comes from. Download not added");
			return;
		}

		$filename = SafeDownloadFilename($origname);
		$formats = DownloadFormats();
		$format = isset($formats[$dl['format']]) ? $dl['format'] : DetectFormat($filename);

		/* the row comes first, because its id names the directory */
		$cols = array_keys($counts);
		$sqlstring = "insert into public_downloads (publicdataset_id, download_name, download_filename, download_desc, download_format, download_status, " . implode(", ", $cols) . ") values (?, ?, ?, ?, ?, 'pending'" . str_repeat(", ?", count($cols)) . ")";
		$params = array_merge(array($datasetid, $dl['name'], $filename, $dl['desc'], $format), array_values($counts));
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'issss' . str_repeat('i', count($cols)), ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		$downloadid = (int)mysqli_insert_id($GLOBALS['linki']);
		mysqli_stmt_close($stmt);
		if ($downloadid < 1) {
			Error("Unable to create the download. Download not added");
			return;
		}

		/* put the file in place */
		$dest = GetPublicDownloadPath($downloadid, $filename);
		$dir = GetPublicDownloadDir($downloadid);
		$placed = false;
		$problem = "";
		if (($dest == "") || ($dir == "")) {
			$problem = "the download directory [downloaddir] is not set";
		}
		elseif (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
			$problem = "unable to create the directory <code>" . htmlspecialchars($dir) . "</code>";
		}
		elseif ($dl['source'] == "upload") {
			$placed = move_uploaded_file($srcpath, $dest);
			if (!$placed) $problem = "unable to save the uploaded file";
		}
		else {
			/* a large file can take a long time to copy */
			set_time_limit(0);
			ignore_user_abort(true);
			$placed = (@link($srcpath, $dest) || @copy($srcpath, $dest));
			if (!$placed) $problem = "unable to copy <code>" . htmlspecialchars($srcpath) . "</code>";
		}

		if (!$placed) {
			RemoveDownloadFiles($downloadid, $filename);
			$sqlstring = "delete from public_downloads where publicdownload_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $downloadid);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$downloadid]);
			mysqli_stmt_close($stmt);
			Error("Download not added: $problem");
			return;
		}
		@chmod($dest, 0664);

		clearstatcache(true, $dest);
		$compressed = (int)filesize($dest);
		$uncompressed = ArchiveUncompressedSize($dest);
		$sqlstring = "update public_downloads set compressed_size = ?, uncompressed_size = ?, download_status = 'complete' where publicdownload_id = ?";
		$params = [$compressed, $uncompressed, $downloadid];
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'iii', ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);

		Notice("Download <b>" . htmlspecialchars($dl['name']) . "</b> added (" . HumanReadableFilesize($compressed) . ")", "Added");
	}


	/* -------------------------------------------- */
	/* ------- UpdateDownload --------------------- */
	/* -------------------------------------------- */
	/* changes a download's details and moves it to $newdatasetid. The file itself can't be changed
	   (its path depends only on the download id, so moving doesn't touch it). Returns the dataset the
	   download is in afterwards, or 0 if the download doesn't exist */
	function UpdateDownload($downloadid, $newdatasetid, $dl) {
		$row = GetDownload($downloadid);
		if ($row === null) {
			Error("Download not found");
			return 0;
		}
		$downloadid = (int)$row['publicdownload_id'];
		$olddatasetid = (int)$row['publicdataset_id'];
		$newdatasetid = (int)$newdatasetid;

		if (GetDataset($newdatasetid) === null) {
			Error("The dataset to move the download to was not found. Download not updated");
			return $olddatasetid;
		}
		$err = DownloadNameError($dl['name']);
		if ($err == "") $counts = ParseCounts($dl['counts'], $err);
		if ($err != "") {
			Error("$err. Download not updated");
			return $olddatasetid;
		}
		$formats = DownloadFormats();
		$format = isset($formats[$dl['format']]) ? $dl['format'] : $row['download_format'];

		$sets = array();
		foreach (array_keys($counts) as $col) $sets[] = "$col = ?";
		$sqlstring = "update public_downloads set publicdataset_id = ?, download_name = ?, download_desc = ?, download_format = ?, " . implode(", ", $sets) . " where publicdownload_id = ?";
		$params = array_merge(array($newdatasetid, $dl['name'], $dl['desc'], $format), array_values($counts), array($downloadid));
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'isss' . str_repeat('i', count($counts)) . 'i', ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);

		$moved = ($newdatasetid != $olddatasetid) ? " and moved to this dataset" : "";
		Notice("Download <b>" . htmlspecialchars($dl['name']) . "</b> updated$moved", "Updated");
		return $newdatasetid;
	}


	/* -------------------------------------------- */
	/* ------- DeleteDownload --------------------- */
	/* -------------------------------------------- */
	/* deletes a download and its file. Returns the dataset it was in, or 0 if it doesn't exist */
	function DeleteDownload($downloadid) {
		$row = GetDownload($downloadid);
		if ($row === null) {
			Error("Download not found");
			return 0;
		}
		$downloadid = (int)$row['publicdownload_id'];
		$datasetid = (int)$row['publicdataset_id'];

		/* keep the row if the file can't be deleted, so the file isn't orphaned */
		if (!RemoveDownloadFiles($downloadid, $row['download_filename'])) {
			Error("Download not deleted");
			return $datasetid;
		}

		$sqlstring = "delete from public_downloads where publicdownload_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $downloadid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$downloadid]);
		mysqli_stmt_close($stmt);

		Notice("Download <b>" . htmlspecialchars($row['download_name'] ?? '') . "</b> and its file deleted", "Deleted");
		return $datasetid;
	}


	/* -------------------------------------------- */
	/* ------- DisplayDataset --------------------- */
	/* -------------------------------------------- */
	/* one dataset and its downloads (every status) */
	function DisplayDataset($datasetid) {
		$ds = GetDataset($datasetid);
		if ($ds === null) {
			Error("Dataset not found");
			DisplayDatasetList();
			return;
		}
		$datasetid = (int)$ds['publicdataset_id'];

		ShowFlashMessage(); /* show any message from a mutating action that redirected here (PRG) */

		$sqlstring = "select * from public_downloads where publicdataset_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $datasetid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$datasetid]);
		mysqli_stmt_close($stmt);
		$downloads = array();
		while ($result && ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)))
			$downloads[] = $row;
		/* natural, case-insensitive sort by name ("Session 2" before "Session 10"). Done in PHP because
		   MariaDB's NATURAL_SORT_KEY() needs 10.7+ */
		usort($downloads, function($a, $b) { return strnatcasecmp((string)($a['download_name'] ?? ''), (string)($b['download_name'] ?? '')); });
		$formats = DownloadFormats();
		?>
		<div class="ui container">
			<a href="admindownloads.php"><i class="arrow left icon"></i> All datasets</a>
			<!-- dataset header: name and description on the left, Edit dataset and owner on the right -->
			<div class="ui segment">
				<div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 1em">
					<h2 class="ui header" style="margin: 0">
						<?=htmlspecialchars($ds['dataset_name'] ?? '')?>
						<? if (trim($ds['dataset_desc'] ?? '') != '') { ?>
						<div class="sub header"><?=nl2br(htmlspecialchars($ds['dataset_desc']))?></div>
						<? } ?>
					</h2>
					<div style="flex-shrink: 0; text-align: right">
						<a href="admindownloads.php?action=editdatasetform&datasetid=<?=$datasetid?>" class="ui basic button" style="margin: 0"><i class="edit icon"></i> Edit dataset</a>
						<div class="ui small grey text" style="margin-top: 0.5em">Owner <?=htmlspecialchars($ds['dataset_owner'] ?? '')?></div>
					</div>
				</div>
			</div>

			<!-- Downloads section header (matches the Access header below), with Add download on the right -->
			<h3 class="ui dividing header" style="display: flex; justify-content: space-between; align-items: flex-end; gap: 1em">
				<div class="content">
					Downloads
					<div class="sub header">Files in this dataset that users can download</div>
				</div>
				<a href="admindownloads.php?action=adddownloadform&datasetid=<?=$datasetid?>" class="ui small primary button" style="flex-shrink: 0; margin: 0 0 0.5em 0"><i class="plus icon"></i> Add download from file</a>
			</h3>

			<table class="ui celled table">
				<thead>
					<tr>
						<th>Download</th>
						<th>File</th>
						<th>Size</th>
						<th>Contents</th>
						<th>Status</th>
						<th>Downloaded</th>
						<th>Created</th>
						<th></th>
					</tr>
				</thead>
				<tbody>
				<?
				$numrows = 0;
				/* totals for the summary footer. A download with no uncompressed size counts its compressed size toward the unzipped total */
				$totalcompressed = 0;
				$totaluncompressed = 0;
				$totalsubjects = null;
				foreach ($downloads as $row) {
					$numrows++;
					$id = (int)$row['publicdownload_id'];
					$name = $row['download_name'] ?? '';
					$status = (string)($row['download_status'] ?? '');
					$compressed = (int)($row['compressed_size'] ?? 0);
					$uncompressed = (int)($row['uncompressed_size'] ?? 0);
					$totalcompressed += $compressed;
					$totaluncompressed += ($uncompressed > 0) ? $uncompressed : $compressed;
					if (($row['num_subjects'] ?? null) !== null) $totalsubjects = ($totalsubjects ?? 0) + (int)$row['num_subjects'];
					$createdate = (string)($row['download_createdate'] ?? '');
					$counts = array();
					foreach (DownloadCountFields() as $col => $label) {
						if (($row[$col] ?? null) !== null) $counts[] = number_format((int)$row[$col]) . " " . strtolower($label);
					}
					$fileexists = ($status != "complete") || is_file(GetPublicDownloadPath($id, $row['download_filename'] ?? ''));
					$statuscolor = array('complete' => 'green', 'error' => 'red', 'running' => 'blue', 'pending' => 'grey');
					?>
					<tr>
						<td>
							<a href="admindownloads.php?action=editdownloadform&downloadid=<?=$id?>"><b><?=htmlspecialchars($name)?></b></a>
							<? if (trim($row['download_desc'] ?? '') != '') { ?><br><span class="ui small grey text"><?=nl2br(htmlspecialchars($row['download_desc']))?></span><? } ?>
						</td>
						<td>
							<tt><?=htmlspecialchars($row['download_filename'] ?? '')?></tt><br>
							<span class="ui small grey text"><?=htmlspecialchars($formats[$row['download_format'] ?? ''] ?? ($row['download_format'] ?? ''))?></span>
							<? if (!$fileexists) { ?><br><span class="ui small red text"><i class="exclamation triangle icon"></i> File is missing</span><? } ?>
						</td>
						<td style="white-space: nowrap">
							<? if ($compressed > 0) { ?>
								<?=HumanReadableFilesize($compressed)?>
								<? if (($uncompressed > 0) && ($uncompressed != $compressed)) { ?><br><span class="ui small grey text"><?=HumanReadableFilesize($uncompressed)?> unzipped</span><? } ?>
							<? } ?>
						</td>
						<td style="white-space: nowrap">
							<!-- subject count, with every object count in the info icon's popup -->
							<? if (($row['num_subjects'] ?? null) !== null) { echo number_format((int)$row['num_subjects']) . " subjects"; } ?>
							<? if (count($counts) > 0) { ?>
							<i class="grey info circle icon downloadcounts" data-html="<?=htmlspecialchars(implode("<br>", array_map('htmlspecialchars', $counts)), ENT_QUOTES)?>" data-variation="small" data-position="left center"></i>
							<? } ?>
						</td>
						<td><span class="ui small <?=$statuscolor[$status] ?? 'grey'?> label"><?=htmlspecialchars(ucfirst($status))?></span></td>
						<td class="right aligned"><?=number_format((int)($row['num_times_downloaded'] ?? 0))?></td>
						<td style="white-space: nowrap"><?=($createdate != '') ? date('M j, Y', strtotime($createdate)) : ''?></td>
						<td class="collapsing">
							<?
							$confirm = "Delete the download [$name] and its file? This can't be undone";
							if (in_array($status, array('pending', 'running'), true))
								$confirm .= ". It is still being created; only delete it if its export has failed or stalled";
							?>
							<!-- actions menu. Delete is a POST, so its menu item confirms and submits the hidden form below -->
							<div class="ui small basic icon dropdown button downloadactions" aria-label="Actions">
								<i class="cog icon"></i>
								<i class="dropdown icon"></i>
								<div class="left menu">
									<? if (($status == "complete") && $fileexists) { ?>
									<a class="item" href="publicdownload.php?id=<?=$id?>"><i class="download icon"></i> Download</a>
									<? } ?>
									<a class="item" href="admindownloads.php?action=editdownloadform&downloadid=<?=$id?>"><i class="edit icon"></i> Edit</a>
									<div class="divider"></div>
									<div class="item" style="color: #db2828" onclick="if (confirm(<?=htmlspecialchars(json_encode($confirm), ENT_QUOTES)?>)) document.getElementById('deletedownload<?=$id?>').submit();"><i class="trash icon"></i> Delete</div>
								</div>
							</div>
							<form method="post" action="admindownloads.php" id="deletedownload<?=$id?>" style="display: none">
								<?=CSRFTokenField()?>
								<input type="hidden" name="action" value="deletedownload">
								<input type="hidden" name="downloadid" value="<?=$id?>">
							</form>
						</td>
					</tr>
					<?
				}
				if ($numrows == 0) {
					?><tr><td colspan="8" class="center aligned"><span class="ui grey text">No downloads in this dataset yet. Add one from a file here, or export data to this dataset from the Search or Packages page</span></td></tr><?
				}
				?>
				</tbody>
				<? if ($numrows > 0) { ?>
				<tfoot>
					<tr>
						<th><b><?=number_format($numrows)?> <?=($numrows == 1) ? "download" : "downloads"?></b></th>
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
						<th></th>
						<th></th>
					</tr>
				</tfoot>
				<? } ?>
			</table>
			<br>
		</div>
		<?
		DisplayGrants($datasetid);
	}


	/* -------------------------------------------- */
	/* ------- DisplayDownloadForm ---------------- */
	/* -------------------------------------------- */
	/* add (from an uploaded or server file) or edit a download's details. Editing can move the
	   download to another dataset, but can't change the file */
	function DisplayDownloadForm($type, $datasetid, $downloadid) {
		if ($type == "edit") {
			$row = GetDownload($downloadid);
			if ($row === null) {
				Error("Download not found");
				DisplayDatasetList();
				return;
			}
			$datasetid = (int)$row['publicdataset_id'];
		}
		else {
			$row = array();
		}
		$ds = GetDataset($datasetid);
		if ($ds === null) {
			Error("Dataset not found");
			DisplayDatasetList();
			return;
		}
		$datasetid = (int)$ds['publicdataset_id'];
		$downloaddir = rtrim(trim($GLOBALS['cfg']['downloaddir'] ?? ''), "/");

		/* every dataset, for moving the download */
		$datasets = array();
		if ($type == "edit") {
			$result = MySQLiQuery("select publicdataset_id, dataset_name from public_datasets order by dataset_name", __FILE__, __LINE__);
			while ($result && !is_array($result) && ($r = mysqli_fetch_array($result, MYSQLI_ASSOC))) {
				$datasets[(int)$r['publicdataset_id']] = $r['dataset_name'];
			}
		}
		?>
		<div class="ui text container">
			<a href="admindownloads.php?action=viewdataset&datasetid=<?=$datasetid?>"><i class="arrow left icon"></i> <?=htmlspecialchars($ds['dataset_name'] ?? '')?></a>
			<h2 class="ui header"><?=($type == "edit") ? "Edit download" : "Add download from file"?></h2>

			<form method="post" action="admindownloads.php" class="ui form" <? if ($type == "add") { ?>enctype="multipart/form-data"<? } ?>>
				<?=CSRFTokenField()?>
				<input type="hidden" name="action" value="<?=($type == "edit") ? "updatedownload" : "adddownload"?>">
				<input type="hidden" name="downloadid" value="<?=(int)$downloadid?>">

				<? if ($type == "add") { ?>
				<input type="hidden" name="datasetid" value="<?=$datasetid?>">
				<h4 class="ui dividing header">File</h4>
				<div class="inline fields">
					<div class="field">
						<div class="ui radio checkbox">
							<input type="radio" name="source" value="upload" id="source_upload" checked onChange="ShowSource()">
							<label for="source_upload">Upload from this computer</label>
						</div>
					</div>
					<div class="field">
						<div class="ui radio checkbox">
							<input type="radio" name="source" value="server" id="source_server" onChange="ShowSource()">
							<label for="source_server">File on the server</label>
						</div>
					</div>
				</div>
				<div class="field" id="field_upload">
					<input type="file" name="uploadfile" id="uploadfile">
					<span class="ui small grey text">Largest upload: <?=htmlspecialchars(MaxUploadSizeString())?>. For larger files, copy the file to the server and use <i>File on the server</i></span>
				</div>
				<div class="field" id="field_server" style="display: none">
					<div class="ui labeled input">
						<div class="ui label"><?=htmlspecialchars($downloaddir)?>/</div>
						<input type="text" name="serverpath" id="serverpath" placeholder="path/to/file.sqrl">
					</div>
					<span class="ui small grey text">A file inside the download directory. It is linked or copied into the download, and the original is left in place</span>
				</div>
				<div class="ui small grey text" id="filesizes" style="display: none"></div>
				<script>
					function ShowSource() {
						var server = document.getElementById('source_server').checked;
						document.getElementById('field_upload').style.display = server ? 'none' : '';
						document.getElementById('field_server').style.display = server ? '' : 'none';
						ReadContents();
					}
				</script>
				<? } else { ?>
				<h4 class="ui dividing header">File</h4>
				<p>
					<tt><?=htmlspecialchars($row['download_filename'] ?? '')?></tt>
					<? if ((int)($row['compressed_size'] ?? 0) > 0) { ?>(<?=HumanReadableFilesize((int)$row['compressed_size'])?><? if ((int)($row['uncompressed_size'] ?? 0) > 0) { ?>, <?=HumanReadableFilesize((int)$row['uncompressed_size'])?> unpacked<? } ?>)<? } ?>
					<br><span class="ui small grey text">The file can't be changed. To use a different file, add a new download</span>
				</p>
				<div class="field">
					<label>Dataset</label>
					<select name="datasetid" class="ui dropdown">
						<? foreach ($datasets as $id => $name) { ?>
						<option value="<?=$id?>" <? if ($id == $datasetid) { echo "selected"; } ?>><?=htmlspecialchars($name)?></option>
						<? } ?>
					</select>
				</div>
				<? } ?>

				<h4 class="ui dividing header">Details</h4>
				<div class="required field">
					<label>Name</label>
					<input type="text" name="downloadname" maxlength="255" required value="<?=htmlspecialchars($row['download_name'] ?? '')?>">
				</div>
				<div class="field">
					<label>Description</label>
					<textarea name="downloaddesc" rows="4"><?=htmlspecialchars($row['download_desc'] ?? '')?></textarea>
				</div>
				<div class="field">
					<label>Format</label>
					<select name="downloadformat" id="downloadformat" class="ui dropdown">
						<? if ($type == "add") { ?><option value="">Detect from the file extension</option><? } ?>
						<? foreach (DownloadFormats() as $value => $label) { ?>
						<option value="<?=$value?>" <? if (($row['download_format'] ?? '') == $value) { echo "selected"; } ?>><?=htmlspecialchars($label)?></option>
						<? } ?>
					</select>
				</div>

				<h4 class="ui dividing header">Contents <span class="ui small grey text">optional, shown to users</span></h4>
				<? if ($type == "add") { ?>
				<p id="contents-status" class="ui small grey text">For a squirrel package, these are filled in from the package's squirrel.json when the file is chosen</p>
				<? } ?>
				<div class="four fields">
				<?
				$i = 0;
				foreach (DownloadCountFields() as $col => $label) {
					if (($i > 0) && ($i % 4 == 0)) { ?></div><div class="four fields"><? }
					$i++;
					$v = $row[$col] ?? null;
					?>
					<div class="field">
						<label><?=$label?></label>
						<input type="number" min="0" step="1" name="<?=$col?>" id="count_<?=$col?>" value="<?=($v === null) ? '' : (int)$v?>">
					</div>
					<?
				}
				?>
				</div>

				<button type="submit" class="ui primary button"><?=($type == "edit") ? "Update" : "Add download"?></button>
				<a href="admindownloads.php?action=viewdataset&datasetid=<?=$datasetid?>" class="ui button">Cancel</a>
			</form>
		</div>
		<? if ($type == "add") { ?>
		<script src="scripts/sqrlreader.js?v=<?=(int)@filemtime(__DIR__ . "/scripts/sqrlreader.js")?>"></script>
		<script>
			/* fill in the Contents counts and show the file sizes when the chosen file is a squirrel
			   package: an upload is read in the browser (scripts/sqrlreader.js), a file on the server by
			   action=readsquirrel. The stored sizes are always measured on the server when the download is
			   added; the ones shown here are a preview */
			var countCols = <?=json_encode(array_keys(DownloadCountFields()))?>;
			var readSeq = 0;

			function HumanSize(bytes) {
				var units = ["B", "KB", "MB", "GB", "TB", "PB"], i = 0;
				bytes = Number(bytes) || 0;
				while ((bytes >= 1024) && (i < units.length - 1)) { bytes /= 1024; i++; }
				return ((i == 0) ? bytes : bytes.toFixed(1)) + " " + units[i];
			}

			function ContentsStatus(text, isError) {
				var el = document.getElementById("contents-status");
				el.textContent = text;
				el.className = "ui small " + (isError ? "red" : "grey") + " text";
			}

			function ShowSizes(compressed, uncompressed) {
				var el = document.getElementById("filesizes");
				if (compressed === null) { el.style.display = "none"; el.textContent = ""; return; }
				el.textContent = HumanSize(compressed) + " compressed, " + HumanSize(uncompressed) + " unpacked";
				el.style.display = "";
			}

			function FillCounts(counts) {
				countCols.forEach(function(col) {
					if (counts[col] !== undefined) document.getElementById("count_" + col).value = counts[col];
				});
			}

			/* true when the chosen format (or, for "Detect", the file name) says squirrel */
			function IsSquirrel(filename) {
				var fmt = document.getElementById("downloadformat").value;
				return (fmt == "squirrel") || ((fmt == "") && /\.sqrl$/i.test(filename || ""));
			}

			function ReadContents() {
				var seq = ++readSeq;
				var server = document.getElementById("source_server").checked;
				ShowSizes(null);

				if (!server) {
					var file = document.getElementById("uploadfile").files[0];
					if (!file || !IsSquirrel(file.name)) { ContentsStatus("For a squirrel package, these are filled in from the package's squirrel.json when the file is chosen", false); return; }
					ContentsStatus("Reading " + file.name + "...", false);
					SqrlReader.ReadPackage(file).then(function(pkg) {
						if (seq != readSeq) return;
						var s = SqrlReader.Summarize(pkg.json);
						FillCounts({ num_subjects: s.subjects, num_studies: s.studies, num_series: s.series, num_observations: s.observations, num_interventions: s.interventions, num_analysis: s.analyses, num_pipelines: s.pipelines, num_experiments: s.experiments });
						var unpacked = 0;
						pkg.entries.forEach(function(e) { if (!e.isDir) unpacked += Number(e.size) || 0; });
						ShowSizes(file.size, unpacked);
						ContentsStatus("Filled in from " + file.name, false);
					}).catch(function(e) {
						if (seq != readSeq) return;
						ContentsStatus("Unable to read the package: " + ((e && e.message) ? e.message : String(e)), true);
					});
					return;
				}

				var path = document.getElementById("serverpath").value.trim();
				if ((path == "") || !IsSquirrel(path)) { ContentsStatus("For a squirrel package, these are filled in from the package's squirrel.json when the file is chosen", false); return; }
				ContentsStatus("Reading " + path + "...", false);
				fetch("admindownloads.php?action=readsquirrel&serverpath=" + encodeURIComponent(path), { credentials: "same-origin" })
					.then(function(r) { return r.json(); })
					.then(function(res) {
						if (seq != readSeq) return;
						if (!res.success) { ContentsStatus("Unable to read the package: " + res.message, true); return; }
						FillCounts(res.counts);
						ShowSizes(res.compressed, res.uncompressed);
						ContentsStatus("Filled in from " + path, false);
					})
					.catch(function() {
						if (seq != readSeq) return;
						ContentsStatus("Unable to read the package (the server's response was not understood)", true);
					});
			}

			document.getElementById("uploadfile").addEventListener("change", ReadContents);
			document.getElementById("serverpath").addEventListener("change", ReadContents);
			document.getElementById("downloadformat").addEventListener("change", ReadContents);
		</script>
		<? } ?>
		<?
	}


	/* ==================================== access grants ==================================== */

	/* -------------------------------------------- */
	/* ------- ParseExpireDate -------------------- */
	/* -------------------------------------------- */
	/* an expiry date from a date input (YYYY-MM-DD) as the end of that day ("YYYY-MM-DD 23:59:59"),
	   or null when left blank (no expiry). Sets $err for anything else */
	function ParseExpireDate($value, &$err) {
		$err = "";
		$value = trim((string)$value);
		if ($value === "")
			return null;
		$d = DateTime::createFromFormat('!Y-m-d', $value);
		if (($d === false) || ($d->format('Y-m-d') !== $value)) {
			$err = "The expiry date [" . htmlspecialchars($value) . "] is not a valid date";
			return null;
		}
		return $value . " 23:59:59";
	}


	/* -------------------------------------------- */
	/* ------- GetGrant --------------------------- */
	/* -------------------------------------------- */
	/* the publicdataset_user row, or null if it doesn't exist */
	function GetGrant($grantid) {
		$grantid = (int)$grantid;
		if ($grantid < 1) return null;

		$sqlstring = "select * from publicdataset_user where publicdatasetuser_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $grantid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$grantid]);
		mysqli_stmt_close($stmt);
		$row = $result ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		return $row ?: null;
	}


	/* -------------------------------------------- */
	/* ------- AddGrant --------------------------- */
	/* -------------------------------------------- */
	/* gives a user access to a dataset. The first grant makes the dataset restricted */
	function AddGrant($datasetid, $userid, $expiredate) {
		$datasetid = (int)$datasetid;
		$userid = (int)$userid;
		if (GetDataset($datasetid) === null) {
			Error("Dataset not found. Access not granted");
			return;
		}

		/* only active users (enabled and not deleted) can be given access */
		$sqlstring = "select username from users where user_id = ? and user_enabled = 1 and (user_deleted is null or user_deleted = 0)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $userid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$userid]);
		$user = $result ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);
		if (!$user) {
			Error("User not found or not active. Access not granted");
			return;
		}
		$username = htmlspecialchars($user['username'] ?? '');

		$expire = ParseExpireDate($expiredate, $err);
		if ($err != "") {
			Error("$err. Access not granted");
			return;
		}

		$sqlstring = "select publicdatasetuser_id from publicdataset_user where publicdataset_id = ? and user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $datasetid, $userid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$datasetid, $userid]);
		$exists = ($result && (mysqli_num_rows($result) > 0));
		mysqli_stmt_close($stmt);
		if ($exists) {
			Error("$username is already listed for this dataset. Change their access in the list instead");
			return;
		}

		$sqlstring = "insert into publicdataset_user (publicdataset_id, user_id, allow_access, access_createdate, access_expiredate) values (?, ?, 1, now(), ?)";
		$params = [$datasetid, $userid, $expire];
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'iis', ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);

		Notice("$username can now download from this dataset" . (($expire === null) ? "" : " until " . htmlspecialchars(substr($expire, 0, 10))), "Access granted");
	}


	/* -------------------------------------------- */
	/* ------- UpdateGrant ------------------------ */
	/* -------------------------------------------- */
	/* turns a user's access on or off and sets its expiry. A user whose access is off still counts as
	   listed, so the dataset stays restricted. Returns the grant's dataset, or 0 if it doesn't exist */
	function UpdateGrant($grantid, $allow, $expiredate) {
		$grant = GetGrant($grantid);
		if ($grant === null) {
			Error("Access entry not found");
			return 0;
		}
		$grantid = (int)$grant['publicdatasetuser_id'];
		$datasetid = (int)$grant['publicdataset_id'];

		$expire = ParseExpireDate($expiredate, $err);
		if ($err != "") {
			Error("$err. Access not changed");
			return $datasetid;
		}
		$allow = ($allow == 1) ? 1 : 0;

		$sqlstring = "update publicdataset_user set allow_access = ?, access_expiredate = ? where publicdatasetuser_id = ?";
		$params = [$allow, $expire, $grantid];
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'isi', ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);

		Notice("Access for " . htmlspecialchars(GetUsernameFromID((int)$grant['user_id']) ?: "user #" . (int)$grant['user_id']) . " updated", "Updated");
		return $datasetid;
	}


	/* -------------------------------------------- */
	/* ------- DeleteGrant ------------------------ */
	/* -------------------------------------------- */
	/* removes a user from a dataset's access list. Removing the last one makes the dataset open to all
	   logged-in users again. Returns the grant's dataset, or 0 if it doesn't exist */
	function DeleteGrant($grantid) {
		$grant = GetGrant($grantid);
		if ($grant === null) {
			Error("Access entry not found");
			return 0;
		}
		$grantid = (int)$grant['publicdatasetuser_id'];
		$datasetid = (int)$grant['publicdataset_id'];

		$sqlstring = "delete from publicdataset_user where publicdatasetuser_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $grantid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$grantid]);
		mysqli_stmt_close($stmt);

		$sqlstring = "select count(*) 'count' from publicdataset_user where publicdataset_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $datasetid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$datasetid]);
		$row = $result ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);
		$remaining = (int)($row['count'] ?? 0);

		$msg = "Access entry for " . htmlspecialchars(GetUsernameFromID((int)$grant['user_id']) ?: "user #" . (int)$grant['user_id']) . " removed";
		if ($remaining == 0)
			$msg .= ". No users are listed now, so <b>every logged-in user</b> can download from this dataset";
		Notice($msg, "Removed");
		return $datasetid;
	}


	/* -------------------------------------------- */
	/* ------- DisplayGrants ---------------------- */
	/* -------------------------------------------- */
	/* the access section of a dataset's page */
	function DisplayGrants($datasetid) {
		$datasetid = (int)$datasetid;

		/* left join: a grant whose user no longer exists is still shown (and still restricts the dataset) */
		$sqlstring = "select g.*, u.username, u.user_fullname, u.user_deleted, u.user_enabled from publicdataset_user g left join users u on u.user_id = g.user_id where g.publicdataset_id = ? order by u.username";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $datasetid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$datasetid]);
		mysqli_stmt_close($stmt);
		$grants = array();
		$listed = array();
		while ($result && ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))) {
			$grants[] = $row;
			$listed[(int)$row['user_id']] = true;
		}

		/* users who can be added: active (enabled and not deleted), not already listed */
		$users = array();
		$result = MySQLiQuery("select user_id, username, user_fullname from users where user_enabled = 1 and (user_deleted is null or user_deleted = 0) order by username", __FILE__, __LINE__);
		while ($result && !is_array($result) && ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))) {
			if (!isset($listed[(int)$row['user_id']]))
				$users[] = $row;
		}
		$now = time();
		?>
		<div class="ui container">
			<h3 class="ui dividing header">
				Access
				<div class="sub header">
					<? if (count($grants) == 0) { ?>
						No users are listed, so <b>every logged-in user</b> can download from this dataset. Add a user to restrict it
					<? } else { ?>
						Only the users below whose access is <b>allowed</b> and not expired can download from this dataset (admins always can). Remove every user to open it to all logged-in users
					<? } ?>
				</div>
			</h3>

			<form method="post" action="admindownloads.php" class="ui form">
				<?=CSRFTokenField()?>
				<input type="hidden" name="action" value="addgrant">
				<input type="hidden" name="datasetid" value="<?=$datasetid?>">
				<div class="inline fields">
					<div class="field">
						<select name="userid" class="ui search dropdown" required>
							<option value="">Add a user...</option>
							<? foreach ($users as $u) { ?>
							<option value="<?=(int)$u['user_id']?>"><?=htmlspecialchars($u['username'] ?? '')?><? if (trim($u['user_fullname'] ?? '') != '') { echo " - " . htmlspecialchars($u['user_fullname']); } ?></option>
							<? } ?>
						</select>
					</div>
					<div class="field">
						<label>Expires</label>
						<input type="date" name="expiredate" title="Leave blank for no expiry">
					</div>
					<button type="submit" class="ui small primary button"><i class="user plus icon"></i> Grant access</button>
				</div>
			</form>

			<? if (count($grants) > 0) { ?>
			<table class="ui very compact celled table">
				<thead>
					<tr>
						<th>User</th>
						<th>Granted</th>
						<th>Access</th>
						<th>Expires <span class="ui small grey text">(blank = never)</span></th>
						<th></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
				<?
				foreach ($grants as $g) {
					$grantid = (int)$g['publicdatasetuser_id'];
					$expire = (string)($g['access_expiredate'] ?? '');
					$expired = ($expire != '') && (strtotime($expire) < $now);
					$allowed = ((int)$g['allow_access'] == 1);
					$created = (string)($g['access_createdate'] ?? '');
					$formid = "grantform$grantid";
					?>
					<tr>
						<td>
							<? if (($g['username'] ?? null) === null) { ?>
								<span class="ui grey text">Deleted user #<?=(int)$g['user_id']?></span>
							<? } else { ?>
								<?=htmlspecialchars($g['username'])?>
								<? if (trim($g['user_fullname'] ?? '') != '') { ?><br><span class="ui small grey text"><?=htmlspecialchars($g['user_fullname'])?></span><? } ?>
								<? if ((int)($g['user_deleted'] ?? 0) == 1) { ?><br><span class="ui small red text">Account deleted</span><? } elseif ((int)($g['user_enabled'] ?? 0) != 1) { ?><br><span class="ui small red text">Account disabled</span><? } ?>
							<? } ?>
						</td>
						<td style="white-space: nowrap"><?=($created != '') ? date('M j, Y', strtotime($created)) : ''?></td>
						<td>
							<div class="ui checkbox">
								<input type="checkbox" name="allow" value="1" form="<?=$formid?>" id="allow<?=$grantid?>" <? if ($allowed) { echo "checked"; } ?>>
								<label for="allow<?=$grantid?>">Allowed</label>
							</div>
							<? if (!$allowed) { ?><span class="ui small red basic label">Blocked</span><? } elseif ($expired) { ?><span class="ui small red basic label">Expired</span><? } ?>
						</td>
						<td>
							<div class="ui mini input">
								<input type="date" name="expiredate" form="<?=$formid?>" value="<?=($expire != '') ? htmlspecialchars(substr($expire, 0, 10)) : ''?>">
							</div>
						</td>
						<td>
							<form method="post" action="admindownloads.php" id="<?=$formid?>" style="display: inline">
								<?=CSRFTokenField()?>
								<input type="hidden" name="action" value="updategrant">
								<input type="hidden" name="grantid" value="<?=$grantid?>">
								<button type="submit" class="ui small basic button"><i class="save icon"></i> Save</button>
							</form>
						</td>
						<td>
							<? PostActionButton("admindownloads.php", array("action" => "deletegrant", "grantid" => $grantid), '<i class="user times icon"></i> Remove', "ui small basic red button", "Remove this user from the dataset's access list?"); ?>
						</td>
					</tr>
					<?
				}
				?>
				</tbody>
			</table>
			<? } ?>
		</div>
		<script>
			$(document).ready(function() {
				$('.ui.search.dropdown').dropdown({ fullTextSearch: true });
				/* the downloads' actions menus: 'hide' so choosing an item doesn't replace the cog with the item's text */
				$('.ui.downloadactions.dropdown').dropdown({ action: 'hide' });
				$('.downloadcounts').popup({ hoverable: false });
			});
		</script>
		<?
	}

?>

<? include("footer.php") ?>
