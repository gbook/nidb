<?
 // ------------------------------------------------------------------------------
 // NiDB calendar_calendars.php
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
	
	ob_start(); // for any page redirects
	session_start();
?>

<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB - Calendar List</title>
	</head>

<body>
	<div id="wrapper">
<?
	require "functions.php";
	require "includes_php.php";
	require "includes_html.php";
	require "menu.php";
	RequireUserPermission('CALENDAR', "the calendar"); /* user permission; admins bypass */

	/* ----- setup variables ----- */
	$action = GetSafeAction(array("add", "edit", "delete")); /* mutating actions require POST + CSRF token */
	$id = (int)GetVariable("id");
	$name = GetVariable("name");
	$description = GetVariable("description");
	$location = GetVariable("location");

	/* check the action */
	if ($action == "addform") {
		AddForm("",$name, $description, $location);
	}
	elseif ($action == "add") {
		Add($name, $description, $location);
	}
	elseif ($action == "editform") {
		EditForm("",$id);
	}
	elseif ($action == "edit") {
		Edit($id, $name, $description, $location);
	}
	elseif ($action == "delete") {
		Delete($id);
	}
	else {
		DisplayList();
	}
	
	
	/* ----------------------------------------------- */
	/* --------- DisplayList ------------------------- */
	/* ----------------------------------------------- */
	function DisplayList() {
		ShowFlashMessage(); /* show any message from a mutating action that redirected here (PRG) */
		?>
		
		<div class="ui container">
			<div class="ui two column grid">
				<div class="column">
					<a href="calendar.php" class="ui button"><i class="arrow alternate circle left icon"></i>Back</a>
				</div>
				<div class="right aligned column">
					<a href="calendar_calendars.php?action=addform" class="ui primary button"><i class="plus square icon"></i>Add Calendar</a>
				</div>
			</div>
		
		<table class="ui celled selectable grey table">
			<thead>
				<tr>
					<th>Name</th>
					<th>Description</th>
					<th>Location</th>
					<th class="center aligned">Delete</th>
				</tr>
			</thead>
			<tbody>
				<?
				$sqlstring = "select * from calendars where calendar_deletedate > now()";
				$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					$id = $row['calendar_id'];
					$name = $row['calendar_name'];
					$description = $row['calendar_description'];
					$location = $row['calendar_location'];
					?>
					<tr>
						<td><a href="calendar_calendars.php?action=editform&id=<?=(int)$id?>" class="ui button"><i class="edit icon"></i><?=htmlspecialchars($name ?? '')?></a></td>
						<td><?=htmlspecialchars($description ?? '')?></td>
						<td><?=htmlspecialchars($location ?? '')?></td>
						<td class="center aligned">
							<form method="post" action="calendar_calendars.php" style="display: inline" onsubmit="return confirm('Are you sure?')">
								<input type="hidden" name="action" value="delete">
								<input type="hidden" name="id" value="<?=(int)$id?>">
								<?=CSRFTokenField()?>
								<button type="submit" class="ui mini basic icon button" title="Delete calendar"><i class="red alternate trash icon"></i></button>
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
	
	
	/* ----------------------------------------------- */
	/* --------- Add --------------------------------- */
	/* ----------------------------------------------- */
	function Add($name, $description, $location) {
		
		/* check if any form elements are bad, if so redisplay the addform */
		if ($name == "") { AddForm("'Calendar Name' is blank",$name, $description, $location); return; }
		if ($description == "") { AddForm("'Description' is blank",$name, $description, $location); return; }
		if ($location == "") { AddForm("'Location' is blank",$name, $description, $location); return; }
		
		/* if we get to this point, its safe to add to the database */
		$stmt = mysqli_prepare($GLOBALS['linki'], "insert into calendars (calendar_name, calendar_description, calendar_location, calendar_createdate, calendar_deletedate) values (?, ?, ?, now(), '3000-01-01 00:00:00')");
		mysqli_stmt_bind_param($stmt, 'sss', $name, $description, $location);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
		mysqli_stmt_close($stmt);
		RedirectWithNotice("Calendar added");
	}	

	
	/* ----------------------------------------------- */
	/* --------- Edit -------------------------------- */
	/* ----------------------------------------------- */
	function Edit($id, $name, $description, $location) {
		$id = (int)$id;
		
		/* check if any form elements are bad, if so redisplay the addform */
		if ($name == "") { EditForm("'<b>Calendar Name</b>' was blank, original values now displayed",$id); return; }
		if ($description == "") { EditForm("'<b>Description</b>' was blank, original values now displayed",$id); return; }
		if ($location == "") { EditForm("'<b>Location</b>' was blank, original values now displayed",$id); return; }
		
		/* if we get to this point, its safe to add to the database */
		$stmt = mysqli_prepare($GLOBALS['linki'], "update calendars set calendar_name = ?, calendar_description = ?, calendar_location = ? where calendar_id = ?");
		mysqli_stmt_bind_param($stmt, 'sssi', $name, $description, $location, $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
		mysqli_stmt_close($stmt);
		RedirectWithNotice("Calendar updated");
	}	

	
	/* ----------------------------------------------- */
	/* --------- Delete ------------------------------ */
	/* ----------------------------------------------- */
	function Delete($id) {
		$id = (int)$id;
		$stmt = mysqli_prepare($GLOBALS['linki'], "update calendars set calendar_deletedate = now() where calendar_id = ?");
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
		mysqli_stmt_close($stmt);
		RedirectWithNotice("Calendar deleted");
	}	


	/* ----------------------------------------------- */
	/* --------- RedirectWithNotice (PRG) ------------ */
	/* ----------------------------------------------- */
	/* a mutating action succeeded: stash the message and redirect to the list (GET), so a
	   refresh/Back doesn't re-submit. Validation failures re-render their form instead. */
	function RedirectWithNotice($msg) {
		ob_start();
		Notice($msg);
		$_SESSION['flash'] = ob_get_clean();
		RedirectTo("calendar_calendars.php");
	}
	
	
	/* ----------------------------------------------- */
	/* --------- AddForm ----------------------------- */
	/* ----------------------------------------------- */
	function AddForm($message, $name, $description, $location) {
	?>
		<div class="ui text container">
			<div class="ui two column grid">
				<div class="column">
					<a href="calendar_calendars.php" class="ui button"><i class="arrow alternate circle left icon"></i>Back</a>
				</div>
			</div>

			<div class="ui attached visible message">
				<div class="header">Add Calendar</div>
			</div>

			<form action="calendar_calendars.php" method="post" id="form1" class="ui form attached fluid segment">
				<input type="hidden" name="action" value="add">
				<?=CSRFTokenField()?>

				<? if ($message != '') { ?>
				<div class="ui negative message"><?=$message?></div>
				<? } ?>

				<div class="required field">
					<label>Calendar Name</label>
					<input type="text" name="name" class="required" value="<?=htmlspecialchars($name ?? '')?>" placeholder="Short calendar name" required autofocus="autofocus">
				</div>

				<div class="field">
					<label>Description</label>
					<input type="text" name="description" class="required" value="<?=htmlspecialchars($description ?? '')?>" placeholder="Calendar description" required>
				</div>

				<div class="field">
					<label>Location</label>
					<input type="text" name="location" class="required" value="<?=htmlspecialchars($location ?? '')?>" placeholder="Calendar location" required>
				</div>

				<input type="submit" value="Add" name="submit" class="ui primary button">
				<a href="calendar_calendars.php" class="ui button">Cancel</a>
			</form>
		</div>
	<?
	}

	
	/* ----------------------------------------------- */
	/* --------- EditForm ---------------------------- */
	/* ----------------------------------------------- */
	function EditForm($message, $id) {
		$id = (int)$id;
	
		$stmt = mysqli_prepare($GLOBALS['linki'], "select * from calendars where calendar_id = ?");
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		if (!$row) { Error("Calendar not found"); return; }
		$name = $row['calendar_name'];
		$description = $row['calendar_description'];
		$location = $row['calendar_location'];
	?>
		<div class="ui text container">
			<div class="ui two column grid">
				<div class="column">
					<a href="calendar_calendars.php" class="ui button"><i class="arrow alternate circle left icon"></i>Back</a>
				</div>
			</div>

			<div class="ui attached visible message">
				<div class="header">Edit Calendar</div>
			</div>

			<form action="calendar_calendars.php" method="post" id="form1" class="ui form attached fluid segment">
				<input type="hidden" name="action" value="edit">
				<?=CSRFTokenField()?>
				<input type="hidden" name="id" value="<?=$id?>">

				<? if ($message != '') { ?>
				<div class="ui negative message"><?=$message?></div>
				<? } ?>

				<div class="required field">
					<label>Calendar Name</label>
					<input type="text" name="name" class="required" value="<?=htmlspecialchars($name ?? '')?>" placeholder="Short calendar name" required autofocus="autofocus">
				</div>

				<div class="field">
					<label>Description</label>
					<input type="text" name="description" class="required" value="<?=htmlspecialchars($description ?? '')?>" placeholder="Calendar description" required>
				</div>

				<div class="field">
					<label>Location</label>
					<input type="text" name="location" class="required" value="<?=htmlspecialchars($location ?? '')?>" placeholder="Calendar location" required>
				</div>

				<input type="submit" value="Save" name="submit" class="ui primary button">
				<a href="calendar_calendars.php" class="ui button">Cancel</a>
			</form>
		</div>
	<?
	}
	
?>
	
<? include("footer.php") ?>



