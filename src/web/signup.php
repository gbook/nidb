<?
 // ------------------------------------------------------------------------------
 // NiDB signup.php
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

	/* buffer output so the POST handlers can redirect (Post/Redirect/GET) */
	ob_start();

	/* the session holds the CAPTCHA, the CSRF token, and flash messages */
	session_start();

	$nologin = true;
 	require "functions.php";
 	require "includes_php.php";

	/* more CAPTCHA code */
	include_once $_SERVER['DOCUMENT_ROOT'] . '/scripts/securimage/securimage.php';

	/* password reset links carry a token in the URL, so don't send it to other sites in a Referer header */
	header("Referrer-Policy: no-referrer");

	/* self-signup is off unless [allowselfsignup] = 1 in the config. A signup only creates a row in
	   users_pending. The person verifies their address and chooses a password in v.php, and an admin
	   approves or rejects it in adminusers.php. Until it is approved, the person has no account of any
	   kind. moduleMaintenance deletes pending signups 7 days after they were made */
	$allowselfsignup = (($GLOBALS['cfg']['allowselfsignup'] ?? '0') == '1');
?>

<html>
	<head>
		<meta charset="utf-8">
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB</title>
	</head>

<body>
<link rel="stylesheet" type="text/css" href="style.css">
<br><br>
<?
	/* ----- setup variables ----- */
	/* the mutating actions must be a POST carrying this session's CSRF token. The "a" link parameter
	   only selects read-only views, so it can't be used to reach a mutating action */
	$action = GetSafeAction(array("create", "rp", "setpassword"));
	$a = GetVariable("a");
	if (($action == "") && in_array($a, array("r", "reset", "msg"), true)) { $action = $a; }

	/* edit variables */
	$email = GetVariable("email");
	$e = GetVariable("e");
	$k = GetVariable("k");
	$firstname = GetVariable("firstname");
	$midname = GetVariable("midname");
	$lastname = GetVariable("lastname");
	$institution = GetVariable("institution");
	$country = GetVariable("country");
	$licenseagree = GetVariable("licenseagree");
	$password = GetVariable("password");
	$passwordcheck = GetVariable("password-check");

	/* ----- determine which action to take ----- */
	switch ($action) {
		case 'create':
			if (!$allowselfsignup) {
				DisplaySignupDisabled();
				break;
			}
			$msg = RequestSignup($email, $firstname, $midname, $lastname, $institution, $country, $licenseagree);
			if ($msg != "") {
				DisplayForm($msg, $email, $firstname, $midname, $lastname, $institution, $country);
			}
			else {
				/* the same message whatever happened to the address (new signup, already pending, existing
				   account, domain not allowed), so the page can't be used to find out which addresses are known */
				$_SESSION['flash'] = "<b>Thank you</b><br><br>If &lt;" . htmlspecialchars(trim((string)$email)) . "&gt; can be used to sign up, an email has been sent to it with a link to verify the address and finish signing up. The link expires in 24 hours.<br><br>An administrator reviews each signup. You will be able to log in once yours is approved.";
				RedirectTo("signup.php?a=msg");
			}
			break;
		case 'r':
			ResetPasswordForm("");
			break;
		case 'rp':
			$msg = RequestPasswordReset($e);
			if ($msg != "") {
				ResetPasswordForm($msg);
			}
			else {
				/* the same message whether or not the address has an account, so this can't be used to find accounts */
				$_SESSION['flash'] = "If an active account uses that address, an email has been sent to it with a link to choose a new password.<br>The link can be used once, and expires in 1 hour.";
				RedirectTo("signup.php?a=msg");
			}
			break;
		case 'reset':
			SetPasswordForm($k, "");
			break;
		case 'setpassword':
			$msg = SetPassword($k, $password, $passwordcheck);
			if ($msg != "") {
				SetPasswordForm($k, $msg);
			}
			else {
				$_SESSION['flash'] = "Your password has been changed.";
				RedirectTo("signup.php?a=msg");
			}
			break;
		case 'msg':
			DisplayMessage();
			break;
		default:
			if ($allowselfsignup) {
				DisplayForm("");
			}
			else {
				DisplaySignupDisabled();
			}
	}


	/* -------------------------------------------- */
	/* ------- DisplayMessage --------------------- */
	/* -------------------------------------------- */
	/* shows the flash message stashed by a POST handler before it redirected here */
	function DisplayMessage() {
		?>
		<div align="center">
		<br><br>
		<? ShowFlashMessage(); ?>
		<br><br>
		<a href="login.php">Go to the login page</a>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplaySignupDisabled -------------- */
	/* -------------------------------------------- */
	function DisplaySignupDisabled() {
		?>
		<div align="center">
		<br><br>
		<b>Self-signup is turned off on this server</b><br><br>
		Contact the site administrator to request an account.<br><br>
		<a href="login.php">Go to the login page</a>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- SignupEmailDomainAllowed ----------- */
	/* -------------------------------------------- */
	/* returns true if $email's domain may self-signup. [allowselfsignupdomains] is a comma or space
	   separated list of domains (e.g. "hhchealth.org, uconn.edu"). Blank allows any domain. A domain
	   must match exactly, so listing example.org does not allow mail.example.org */
	function SignupEmailDomainAllowed($email) {
		$list = strtolower(trim($GLOBALS['cfg']['allowselfsignupdomains'] ?? ''));
		if ($list == "") {
			return true;
		}

		$at = strrpos($email, '@');
		if ($at === false) {
			return false;
		}
		$domain = strtolower(substr($email, $at + 1));

		foreach (preg_split('/[\s,]+/', $list, -1, PREG_SPLIT_NO_EMPTY) as $allowed) {
			if ($domain === ltrim($allowed, '@')) {
				return true;
			}
		}
		return false;
	}


	/* -------------------------------------------- */
	/* ------- RequestSignup ---------------------- */
	/* -------------------------------------------- */
	/* handles the signup form. Returns an error message to show with the form if the input is invalid
	   or this client has made too many requests, otherwise "". Whether the address was new, already
	   pending, already an account, or not allowed is never revealed: the caller shows the same message
	   for all of them, and only the owner of the address learns anything, by email.

	   What is emailed (at most once per address every 5 minutes):
	     - new address, or a pending signup that isn't verified yet: a new verification link, valid 24
	       hours. Any earlier link stops working.
	     - an existing account: a notice that the account exists, pointing to password reset
	     - a verified pending signup (waiting for an admin), or a domain that isn't allowed: nothing

	   No password is taken here. The owner of the address chooses it in v.php, so nobody can sign up
	   someone else's address with a password they know. The name, institution and country typed here
	   are shown in v.php, where the owner can correct them before verifying */
	function RequestSignup($email, $firstname, $midname, $lastname, $institution, $country, $licenseagree) {
		$email = trim((string)($email ?? ''));
		$firstname = trim((string)($firstname ?? ''));
		$midname = trim((string)($midname ?? ''));
		$lastname = trim((string)($lastname ?? ''));
		$institution = trim((string)($institution ?? ''));
		$country = trim((string)($country ?? ''));

		$securimage = new Securimage();
		if ($securimage->check($_POST['captcha_code'] ?? '') == false) {
			return "CAPTCHA code entered was incorrect";
		}
		if ($email == "") {
			return "Email was blank";
		}
		if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			return "Email address is not valid";
		}
		/* the address becomes the username, which is varchar(45) */
		if (strlen($email) > 45) {
			return "Email address is too long (maximum 45 characters)";
		}
		if (!IsValidUsername($email)) {
			return "Email address can only contain letters, numbers, and the characters . _ @ + -";
		}
		$err = CheckSignupDetails($firstname, $midname, $lastname, $institution, $country);
		if ($err != "") {
			return $err;
		}
		if ($licenseagree !== "1") {
			return "You must agree to the terms of service";
		}

		/* limit each client to 5 signup requests an hour, so one source can't send verification emails
		   to a long list of addresses. REMOTE_ADDR is used, not X-Forwarded-For, which the client controls */
		$clientip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
		$sqlstring = "select count(*) 'count' from signup_attempts where client_ip = ? and attempt_date > date_sub(now(), interval 1 hour)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $clientip);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$clientip]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		if ((int)$row['count'] >= 5) {
			return "Too many signup requests have come from your network. Try again in an hour.";
		}

		/* the per-address limit is kept by a hash of the address, so signup_attempts doesn't hold addresses */
		$emailhash = hash('sha256', strtolower($email));
		$sqlstring = "select count(*) 'count' from signup_attempts where email_hash = ? and emailed = 1 and attempt_date > date_sub(now(), interval 5 minute)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $emailhash);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, ['[hash]']);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$recentlyemailed = ((int)$row['count'] > 0);

		$emailed = 0;
		if ((SignupEmailDomainAllowed($email)) && (!$recentlyemailed)) {
			$emailed = SendSignupEmail($email, $firstname, $midname, $lastname, $institution, $country) ? 1 : 0;
		}

		/* record the request (also when nothing was sent) for the per-client and per-address limits.
		   moduleMaintenance deletes these after a day */
		$sqlstring = "insert into signup_attempts (client_ip, email_hash, emailed, attempt_date) values (?, ?, ?, now())";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ssi', $clientip, $emailhash, $emailed);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$clientip, '[hash]', $emailed]);
		mysqli_stmt_close($stmt);

		return "";
	}


	/* -------------------------------------------- */
	/* ------- SendSignupEmail -------------------- */
	/* -------------------------------------------- */
	/* does the database work for a signup request that passed validation and the rate limits, and sends
	   the email the address should get (see RequestSignup). Returns true if an email was sent */
	function SendSignupEmail($email, $firstname, $midname, $lastname, $institution, $country) {
		$siteurl = $GLOBALS['cfg']['siteurl'] ?? '';

		/* an existing account (enabled, disabled, or deleted) can't be signed up again. Tell the owner what
		   they can do, which depends on the account: password reset only works for enabled Standard accounts
		   (see RequestPasswordReset). Only the owner of the address gets this email, so the advice reveals
		   nothing to whoever submitted the form. More than one account can match (by username or by email);
		   the most useful advice wins */
		$sqlstring = "select login_type, user_enabled, user_deleted from users where username = ? or user_email = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ss', $email, $email);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$email, $email]);
		$numaccounts = 0;
		$canreset = false;
		$caninstitutional = false;
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$numaccounts++;
			$active = (((int)$row['user_enabled'] == 1) && ((int)($row['user_deleted'] ?? 0) != 1));
			if (($active) && ($row['login_type'] == 'Standard')) { $canreset = true; }
			elseif ($active) { $caninstitutional = true; }
		}
		mysqli_stmt_close($stmt);
		if ($numaccounts > 0) {
			if ($canreset) {
				$advice = "If you have forgotten your password, you can reset it here: <a href=\"$siteurl/signup.php?a=r\">$siteurl/signup.php?a=r</a>";
			}
			elseif ($caninstitutional) {
				$advice = "This account logs in with your institutional username and password, which are not managed by NiDB, so they can't be reset here. Log in at <a href=\"$siteurl/login.php\">$siteurl/login.php</a>. If you can't, contact your institution's IT support.";
			}
			else {
				$adminemail = trim($GLOBALS['cfg']['adminemail'] ?? '');
				$advice = "The account is not active. If you need access, contact the site administrator" . (($adminemail != "") ? " at " . htmlspecialchars($adminemail) : "") . ".";
			}
			$body = "Someone, possibly you, asked to create an NiDB account on $siteurl with this email address. An account with this address already exists, so no new account was created.<br><br>$advice<br><br>If you did not make this request, you can ignore this email.";
			return SendEmail($email, 'NiDB account request', $body, 0);
		}

		/* signups older than 7 days are gone, even if moduleMaintenance hasn't run yet */
		$sqlstring = "delete from users_pending where (username = ? or user_email = ?) and signupdate < date_sub(now(), interval 7 day)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ss', $email, $email);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$email, $email]);
		mysqli_stmt_close($stmt);

		$sqlstring = "select user_id, email_verified from users_pending where username = ? or user_email = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ss', $email, $email);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$email, $email]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);

		/* verified and waiting for an admin: nothing to send, and nothing changes */
		if (($row) && ((int)$row['email_verified'] == 1)) {
			return false;
		}

		/* the key is random, and only its SHA-256 is stored, so it can't be guessed or read back out of
		   the table */
		$emailkey = bin2hex(random_bytes(32));
		$keyhash = hash('sha256', $emailkey);

		$isnew = false;
		if ($row) {
			/* signed up before but not verified: replace the details and the key, so only the newest link
			   works. The 7 days start again. No password is stored until the owner verifies */
			$userpendingid = (int)$row['user_id'];
			$sqlstring = "update users_pending set user_firstname = ?, user_midname = ?, user_lastname = ?, user_institution = ?, user_country = ?, password = null, emailkey = ?, key_expires = date_add(now(), interval 24 hour), last_email_sent = now(), signupdate = now() where user_id = ? and email_verified = 0";
			$params = [$firstname, $midname, $lastname, $institution, $country, $keyhash, $userpendingid];
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'ssssssi', ...$params);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$firstname, $midname, $lastname, $institution, $country, '[key]', $userpendingid]);
			$changed = mysqli_stmt_affected_rows($stmt);
			mysqli_stmt_close($stmt);
			/* verified between the select and the update */
			if ($changed < 1) {
				return false;
			}
		}
		else {
			/* insert ignore: if two requests for the same address race, the unique key on user_email
			   lets only one row in */
			$sqlstring = "insert ignore into users_pending (username, password, user_instanceid, user_fullname, user_firstname, user_midname, user_lastname, user_institution, user_country, user_email, emailkey, key_expires, email_verified, last_email_sent, signupdate) values (?, null, 0, '', ?, ?, ?, ?, ?, ?, ?, date_add(now(), interval 24 hour), 0, now(), now())";
			$params = [$email, $firstname, $midname, $lastname, $institution, $country, $email, $keyhash];
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'ssssssss', ...$params);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, ['[email]', $firstname, $midname, $lastname, $institution, $country, '[email]', '[key]']);
			$changed = mysqli_stmt_affected_rows($stmt);
			$userpendingid = (int)mysqli_insert_id($GLOBALS['linki']);
			mysqli_stmt_close($stmt);
			if ($changed < 1) {
				return false;
			}
			$isnew = true;
		}

		$url = "$siteurl/v.php?k=$emailkey";
		$body = "<b>Finish signing up for NiDB</b><br><br>Someone, hopefully you, asked to create an NiDB account on $siteurl with this email address. To continue, open the link below (or copy and paste it into a browser), check your details, and choose a password. The link expires in 24 hours.<br><br><a href=\"$url\">$url</a><br><br>An administrator then reviews the signup. You will be able to log in once it is approved.<br><br>If you did not make this request, ignore this email. Nothing is created unless the link is used.";
		if (SendEmail($email, 'Verify your NiDB email address', $body, 0)) {
			return true;
		}

		/* the email didn't go out. A new row is removed. An updated one keeps a key nobody received,
		   which is harmless, and the person can ask again right away (no email was recorded) */
		if ($isnew) {
			$sqlstring = "delete from users_pending where user_id = ? and email_verified = 0";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $userpendingid);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$userpendingid]);
			mysqli_stmt_close($stmt);
		}
		error_log("NiDB signup.php: unable to send the signup verification email");
		return false;
	}


	/* -------------------------------------------- */
	/* ------- DisplayForm ------------------------ */
	/* -------------------------------------------- */
	function DisplayForm($message, $email="", $firstname="", $midname="", $lastname="", $institution="", $country="") {
		$country = (string)($country ?? '');
		?>
			<form method="post" action="signup.php">
			<input type="hidden" name="action" value="create">
			<?=CSRFTokenField()?>

			<table width="100%" height="90%">
				<tr>
					<td align="center" valign="middle">
						<table cellpadding="5" class="editor" width="60%">
							<tr>
								<td colspan="2" align="center" style="background-color: #3B5998; color: white; font-weight: bold; border-radius:5px">
									Sign up for an NiDB account
								</td>
							</tr>
							<tr>
								<td colspan="2" align="center" style="font-size:10pt; color: #444">
								<? if (($GLOBALS['cfg']['sitetype'] ?? '') == "commercial") { ?>
								<?=htmlspecialchars($GLOBALS['cfg']['sitename'] ?? '')?> is transitioning to an automated hosting service. In the meantime, instances must still be created manually. If you want to create a new instance, and therefore a new billing account, contact the site administrator after you create an NiDB login.
								<? } else { ?>
								Fill out the information below. You will receive an email with a link to verify your address and choose a password. An administrator then reviews the signup before you can log in.
								<? } ?>
								<? if ($message != "") { ?><br><br><b style="color: red"><?=htmlspecialchars($message)?></b><? } ?>
								</td>
							</tr>
							<tr>
								<td class="label">Name</td>
								<td>
									<input type="text" name="firstname" maxlength="50" required autofocus="autofocus" value="<?=htmlspecialchars($firstname ?? '')?>" placeholder="First">&nbsp;<input type="text" name="midname" maxlength="50" style="width:60px" value="<?=htmlspecialchars($midname ?? '')?>" placeholder="Middle">&nbsp;<input type="text" name="lastname" maxlength="50" required value="<?=htmlspecialchars($lastname ?? '')?>" placeholder="Last">
								</td>
							</tr>
							<tr>
								<td class="label">Email</td>
								<td>
									<input type="email" name="email" maxlength="45" size="50" required value="<?=htmlspecialchars($email ?? '')?>">
								</td>
							</tr>
							<tr>
								<td class="label">Institution</td>
								<td>
									<input type="text" name="institution" maxlength="100" size="50" required value="<?=htmlspecialchars($institution ?? '')?>">
								</td>
							</tr>
							<tr>
								<td class="label">Country</td>
								<td>
									<select name="country" required>
									<option value="">Select a country...</option>
									<? foreach (GetCountryList() as $code => $name) { ?>
									<option value="<?=htmlspecialchars($code)?>" <? if ($code === $country) { echo "selected"; } ?>><?=htmlspecialchars($name)?></option>
									<? } ?>
									</select>
								</td>
							</tr>
							<tr>
								<td colspan="2" style="font-size:10pt; color: #444">
									<br><br>
									<b>Terms of Service</b>
									<textarea style="width:100%; height:200px" readonly><?=htmlspecialchars((string)@file_get_contents('license.txt'))?></textarea><br>
									<label><input type="checkbox" name="licenseagree" value="1" required> I agree to the terms and conditions listed above</label>
								</td>
							</tr>
							<tr>
								<td colspan="2" align="center">
									<img id="captcha" src="scripts/securimage/securimage_show.php" alt="CAPTCHA Image" />
									<br>
									<span class="tiny">Enter the CAPTCHA code</span>
									<input type="text" name="captcha_code" size="10" maxlength="6" required autocomplete="off" />
									<a href="#" style="font-size:9pt" onclick="document.getElementById('captcha').src = 'scripts/securimage/securimage_show.php?' + Math.random(); return false"><img src="images/refresh16.png" title="Get new image"></a>
								</td>
							</tr>
							<tr>
								<td colspan="2" align="center">
									<input type="submit" value="Sign up" class="ui primary button">
								</td>
							</tr>
						</table>
					</td>
				</tr>
			</table>

			</form>
		<?
	}


	/* -------------------------------------------- */
	/* ------- ResetPasswordForm ------------------ */
	/* -------------------------------------------- */
	function ResetPasswordForm($msg) {
		?>
			<form method="post" action="signup.php">
			<input type="hidden" name="action" value="rp">
			<?=CSRFTokenField()?>

			<div align="center">
			<table style="border: 1px solid #ccc; padding:5px">
				<tr>
					<td align="center" style="color: darkred"><?=htmlspecialchars($msg)?></td>
					<td align="center" style="color: #555; font-size: 10pt">
						<img id="captcha" src="scripts/securimage/securimage_show.php" alt="CAPTCHA Image" />
						<br>
						<span class="tiny">Enter the CAPTCHA code</span>
						<input type="text" name="captcha_code" size="10" maxlength="6" />
						<a href="#" style="font-size:9pt" onclick="document.getElementById('captcha').src = 'scripts/securimage/securimage_show.php?' + Math.random(); return false"><img src="images/refresh16.png" title="Get new image"></a>
						<br>
						Enter email <input type="email" name="e" required>
						&nbsp;
						<input type="submit" value="Email me a reset link" class="ui primary button">
					</td>
				</tr>
			</table>
			</div>
			</form>
		<?
	}


	/* -------------------------------------------- */
	/* ------- RequestPasswordReset --------------- */
	/* -------------------------------------------- */
	/* emails a single-use link to choose a new password. Nothing about the account changes until the
	   link is used, so a request made by someone else can't lock the owner out. Returns "" (also when
	   no account matches, so the response doesn't reveal which addresses have accounts), or an error
	   message to show with the form */
	function RequestPasswordReset($email) {
		$email = trim($email ?? '');

		$securimage = new Securimage();
		if ($securimage->check($_POST['captcha_code'] ?? '') == false) {
			return "CAPTCHA code entered was incorrect";
		}
		if ($email == "") {
			return "Email was blank";
		}

		/* only enabled accounts whose password is stored in NiDB (Standard) can be reset. 'recent' is
		   true if a link was sent in the last 5 minutes (links last 1 hour), so repeated requests don't
		   flood the inbox */
		$sqlstring = "select user_id, user_email, (user_resetexpires is not null and user_resetexpires > date_add(now(), interval 55 minute)) 'recent' from users where (username = ? or user_email = ?) and login_type = 'Standard' and user_enabled = 1 and (user_deleted is null or user_deleted = 0)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ss', $email, $email);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$email, $email]);
		mysqli_stmt_close($stmt);

		$accounts = array();
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$accounts[] = $row;
		}

		foreach ($accounts as $row) {
			if ($row['recent']) { continue; }

			/* send to the address on the account, not the one typed into the form */
			$to = trim($row['user_email'] ?? '');
			if ($to == "") { continue; }

			SendPasswordResetLink((int)$row['user_id'], $to);
		}

		return "";
	}


	/* -------------------------------------------- */
	/* ------- GetResetUserID --------------------- */
	/* -------------------------------------------- */
	/* returns the user_id that a password reset token belongs to, or 0 if the token is malformed,
	   unknown, used, or expired */
	function GetResetUserID($k) {
		if ((!is_string($k)) || (!preg_match('/^[0-9a-f]{64}$/', $k))) {
			return 0;
		}
		$tokenhash = hash('sha256', $k);

		$sqlstring = "select user_id from users where user_resettoken = ? and user_resetexpires > now() and login_type = 'Standard' and user_enabled = 1";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $tokenhash);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, ['[token]']);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);

		return $row ? (int)$row['user_id'] : 0;
	}


	/* -------------------------------------------- */
	/* ------- SetPasswordForm -------------------- */
	/* -------------------------------------------- */
	function SetPasswordForm($k, $msg) {
		if (GetResetUserID($k) < 1) {
			?>
			<div align="center">
			<br><br>
			<b>This password reset link is not valid</b><br><br>
			It may have expired or already been used. <a href="signup.php?a=r">Request a new link</a>
			</div>
			<?
			return;
		}
		?>
			<form method="post" action="signup.php">
			<input type="hidden" name="action" value="setpassword">
			<input type="hidden" name="k" value="<?=htmlspecialchars($k)?>">
			<?=CSRFTokenField()?>

			<div align="center">
			<table style="border: 1px solid #ccc; padding:5px" cellpadding="5">
				<tr>
					<td colspan="2" align="center"><b>Choose a new password</b><br><span style="color: darkred"><?=htmlspecialchars($msg)?></span></td>
				</tr>
				<tr>
					<td>New password</td>
					<td><input type="password" name="password" maxlength="50" pattern=".{8,50}" required autofocus> <span class="tiny">Minimum 8 characters</span></td>
				</tr>
				<tr>
					<td>Re-enter password</td>
					<td><input type="password" name="password-check" maxlength="50" required></td>
				</tr>
				<tr>
					<td colspan="2" align="center"><input type="submit" value="Change password" class="ui primary button"></td>
				</tr>
			</table>
			</div>
			</form>
		<?
	}


	/* -------------------------------------------- */
	/* ------- SetPassword ------------------------ */
	/* -------------------------------------------- */
	/* sets the new password and clears the token in one statement, so a token works only once.
	   Returns "" on success, or an error message to show with the form */
	function SetPassword($k, $password, $passwordcheck) {
		$password = $password ?? '';
		$passwordcheck = $passwordcheck ?? '';

		$userid = GetResetUserID($k);
		if ($userid < 1) {
			return "This password reset link is not valid";
		}
		if (strlen($password) < 8) {
			return "Password must be at least 8 characters";
		}
		if ($password !== $passwordcheck) {
			return "Passwords do not match";
		}

		$tokenhash = hash('sha256', $k);
		$sqlstring = "update users set password = sha1(?), user_resettoken = null, user_resetexpires = null where user_id = ? and user_resettoken = ? and user_resetexpires > now()";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'sis', $password, $userid, $tokenhash);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, ['[password]', $userid, '[token]']);
		$changed = mysqli_stmt_affected_rows($stmt);
		mysqli_stmt_close($stmt);

		if ($changed < 1) {
			return "This password reset link is not valid";
		}

		return "";
	}


ob_end_flush();
	
?>
