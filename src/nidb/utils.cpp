/* ------------------------------------------------------------------------------
  NIDB utils.cpp
  Copyright (C) 2004 - 2025
  Gregory A Book <gregory.book@hhchealth.org> <gregory.a.book@gmail.com>
  Olin Neuropsychiatry Research Center, Hartford Hospital
  ------------------------------------------------------------------------------
  GPLv3 License:

  This program is free software: you can redistribute it and/or modify
  it under the terms of the GNU General Public License as published by
  the Free Software Foundation, either version 3 of the License, or
  (at your option) any later version.

  This program is distributed in the hope that it will be useful,
  but WITHOUT ANY WARRANTY; without even the implied warranty of
  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
  GNU General Public License for more details.

  You should have received a copy of the GNU General Public License
  along with this program.  If not, see <http://www.gnu.org/licenses/>.
  ------------------------------------------------------------------------------ */

#include "utils.h"

/* ---------------------------------------------------------- */
/* --------- Print ------------------------------------------ */
/* ---------------------------------------------------------- */
/**
 * @brief Print a string to stdout.
 * @param s String to print.
 * @param n If true, append a newline.
 * @param pad If true, pad the output to 80 characters.
 */
void Print(QString s, bool n, bool pad) {
    if (n)
        if (pad)
            printf("%-80s\n", s.toStdString().c_str());
        else
            printf("%s\n", s.toStdString().c_str());
    else
        if (pad)
            printf("%-80s", s.toStdString().c_str());
        else
            printf("%s", s.toStdString().c_str());
}


/* ---------------------------------------------------------- */
/* --------- CreateCurrentDateTime -------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Create a formatted string for the current date and time.
 * @param format Numeric format selector.
 * @return Current date and/or time formatted according to the selector.
 */
QString CreateCurrentDateTime(int format) {
    QString date;

    QDateTime d = QDateTime::currentDateTime();
    switch (format) {
        case 1:
            date = d.toString("yyyy/MM/dd HH:mm:ss"); break;
        case 2:
            date = d.toString("yyyy-MM-dd HH:mm:ss"); break;
        case 3:
            date = d.toString("yyyy/MM/dd"); break;
        case 4:
            date = d.toString("yyyy-MM-dd"); break;
        case 5:
            date = d.toString("HH:mm:ss"); break;
        default:
            date = d.toString("yyyy/MM/dd HH:mm:ss");
    }

    return date;
}


/* ---------------------------------------------------------- */
/* --------- CreateLogDate ---------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Create a compact timestamp string for log names or entries.
 * @return Current date and time formatted as yyyyMMddHHmmss.
 */
QString CreateLogDate() {
    QString date;

    QDateTime d = QDateTime::currentDateTime();
    date = d.toString("yyyyMMddHHmmss");

    return date;
}


/* ---------------------------------------------------------- */
/* --------- SystemCommand ---------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Run a shell command and collect its output.
 *
 * This function does not work in Windows.
 *
 * @param s Command string to execute.
 * @param detail If true, include the command and elapsed time in the result.
 * @param truncate If true, truncate very large command output.
 * @return Command output, optionally wrapped with execution details.
 */
QString SystemCommand(QString s, bool detail, bool truncate) {

    double starttime = double(QDateTime::currentMSecsSinceEpoch());
    QString ret;
    QString output;
    QString buffer;
    QProcess *process = new QProcess();

    /* in the off chance a null-terminator snuck in here */
    s.replace('\u0000', "");

    /* start QProcess and check if it started */
    process->start("sh", QStringList() << "-c" << s);
    if (!process->waitForStarted()) {
        output = "QProcess failed to start, with error [" + process->errorString() + "]";
    }
    /* collect the output */
    while(process->waitForReadyRead(-1)) {
        buffer = QString(process->readAll());
        output += buffer;
        //if (!bufferOutput)
        //	n->WriteLog(buffer,0,false);
    }
    /* check if it finished */
    process->waitForFinished();
    //if (!process->waitForFinished()) {
    //    output = "QProcess failed to finish, with error [" + process->errorString() + "]";
    //}

    delete process;

    double elapsedtime = (double(QDateTime::currentMSecsSinceEpoch()) - starttime + 0.000001)/1000.0; /* add tiny decimal to avoid a divide by zero */

    output = output.trimmed();
    output.replace("’", "'");
    output.replace("‘", "'");

    if (truncate)
        if (output.size() > 20000)
            output = output.left(10000) + "\n\n     ...\n\n     OUTPUT TRUNCATED. Displaying only first and last 10,000 characters\n\n     ...\n\n" + output.right(10000);

    if (detail)
        ret = QString("Executed command [%1], Output [%2], elapsed time [%3 sec]").arg(s).arg(output).arg(elapsedtime, 0, 'f', 3);
    else
        ret = output;

    return ret;
}


/* ---------------------------------------------------------- */
/* --------- NiftiInfo -------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Read a NIfTI file's header via FSL's `fslhd` and return it as a key/value hash.
 *
 * `fslhd` prints one "key<whitespace>value" per line; the key is the first token and
 * the value is the remainder of the line (which may itself contain spaces, e.g. the
 * s/qform matrix rows). Lines with a key but no value are stored with an empty value.
 *
 * @param niftipath Full path to the .nii or .nii.gz file
 * @param fslprefix Optional shell prefix that sets up the FSL environment (e.g.
 *                  "export FSLDIR=...; source ${FSLDIR}/etc/fslconf/fsl.sh; export PATH=$PATH:.../bin; ").
 *                  If empty, `fslhd` is expected to be on the PATH.
 * @return QHash of the fslhd key/value pairs; empty if fslhd produced no output
 */
QHash<QString, QString> NiftiInfo(QString niftipath, QString fslprefix) {
    QHash<QString, QString> info;

    QString cmd = fslprefix + "fslhd " + ShellQuote(niftipath);
    QString output = SystemCommand(cmd, false, false);

    static const QRegularExpression whitespace("\\s+");
    const QStringList lines = output.split('\n', Qt::SkipEmptyParts);
    for (const QString &rawline : lines) {
        const QString line = rawline.trimmed();
        if (line.isEmpty())
            continue;

        const int sep = line.indexOf(whitespace);
        if (sep < 0) {
            /* key with no value */
            info.insert(line, "");
            continue;
        }
        const QString key = line.left(sep);
        const QString value = line.mid(sep).trimmed();
        info.insert(key, value);
    }

    return info;
}


/* ---------------------------------------------------------- */
/* --------- SandboxedSystemCommand ------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Run a shell command inside a firejail sandbox.
 *
 * This function does not work in Windows.
 *
 * @param s Command string to execute from inside the sandbox directory.
 * @param dir Directory to expose as the private sandbox.
 * @param output Receives command output or an error message.
 * @param timeout Firejail timeout value.
 * @param detail If true, include command and elapsed-time details in output.
 * @param truncate If true, truncate very large command output.
 * @return true if the process completed without a QProcess error.
 */
bool SandboxedSystemCommand(QString s, QString dir, QString &output, QString timeout, bool detail, bool truncate) {

    double starttime = double(QDateTime::currentMSecsSinceEpoch());
    bool ret = true;
    QString outStr;
    QProcess process;
    double elapsedtime(0.0);

    /* check if the temp directory exists */
    QDir d(dir);
    if (!d.exists()) {
        output = "Error, sandbox dir [" + dir + "] does not exist";
        return false;
    }

    /* change to the home directory, which is where the jailed files will appear after running "firejail --private" */
    QDir::setCurrent("~");
    process.setProcessChannelMode(QProcess::MergedChannels);
    /* start the process */
    process.start("sh", QStringList() << "-c" << "firejail --timeout=" + timeout + " --quiet --private-cwd --private=" + dir + " ./" + s);
    QString command = "sh -cl 'firejail --timeout=" + timeout + " --quiet --private-cwd --private=" + dir + " ./" + s + "'";

    /* get the output, and wait for it to finish */
    if (process.waitForStarted(-1)) {
        while(process.waitForReadyRead(-1)) {
            outStr += process.readAll();
        }
    }
    process.waitForFinished();

    /* process should be done by now, check if there was an error */
    if ((process.errorString().trimmed() != "") && (process.errorString().trimmed() != "Unknown error")) {
        outStr += QString("Error [%1]. Exit status [%2]").arg(process.errorString()).arg(process.exitStatus());
        switch (process.error()) {
            case QProcess::FailedToStart: outStr += "Program failed to start. Executable not found?"; break;
            case QProcess::Crashed: outStr += "Program crashed"; break;
            case QProcess::Timedout: outStr += "Program timed out"; break;
            case QProcess::WriteError: outStr += "Program encountered a write error"; break;
            case QProcess::ReadError: outStr += "Program encountered a write error"; break;
            case QProcess::UnknownError: outStr += "Program encountered unknown error"; break;
        }
        ret = false;
    }
    else {
        elapsedtime = (double(QDateTime::currentMSecsSinceEpoch()) - starttime + 0.000001)/1000.0; /* add tiny decimal to avoid a divide by zero */

        outStr = outStr.trimmed();
        outStr.replace("’", "'");
        outStr.replace("‘", "'");

        /* truncate only if there was no error */
        if (truncate)
            if (outStr.size() > 10000)
                outStr = outStr.left(5000) + "\n\n     ...\n\n     OUTPUT TRUNCATED. Displaying only first and last 5,000 characters\n\n     ...\n\n" + outStr.right(5000);
    }

    /* format the final output */
    if (detail)
        output = QString("Executed command [%1], Output [%2], elapsed time [%3 sec]").arg(command).arg(outStr).arg(elapsedtime, 0, 'f', 3);
    else
        output = outStr;

    return ret;
}


/* ---------------------------------------------------------- */
/* --------- MakePath --------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Create a directory path if it does not already exist.
 * @param p Path to create.
 * @param msg Receives a status or error message.
 * @param perm777 If true, chmod the path to 777 after creation.
 * @return true if the path exists or was created successfully.
 */
bool MakePath(QString p, QString &msg, bool perm777) {

    if ((p == "") || (p == ".") || (p == "..") || (p == "/") || (p.contains("//")) || (p == "/root") || (p == "/home")) {
        msg = "Path [" + p + "] is not valid";
        return false;
    }

    /* remove non printable unicode characters */
    p.replace('\u0000', "");

    QDir d(p);

    if(!d.exists() && !d.mkpath(p)) {
        msg = "MakePath() Error creating path [" + p + "]";
        return false;
    }
    else
        msg = "MakePath() Path already exists or was created successfuly [" + p + "]";

    if (perm777)
        SystemCommand("chmod 777 " + p);

    return true;
}


/* ---------------------------------------------------------- */
/* --------- RemoveDir -------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Recursively remove a directory after basic safety checks.
 * @param p Directory path to remove.
 * @param msg Receives an error message if removal fails.
 * @return true if the directory was removed successfully.
 */
// bool RemoveDir(QString p, QString &msg) {

//     if ((p == "") || (p == ".") || (p == "..") || (p == "/") || (p.contains("//")) || (p.startsWith("/root")) || (p == "/home")) {
//         msg = "Path is not valid [" + p + "]";
//         return false;
//     }

//     QDir path(p);
//     if (path.removeRecursively()) {
//         return true;
//     }
//     else {
//         msg = "Unable to delete directory";
//         return false;
//     }
// }


/* ---------------------------------------------------------- */
/* --------- GenerateRandomString --------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Generate a random alphanumeric string.
 * @param n Number of characters to generate.
 * @return Random string containing letters and digits.
 */
QString GenerateRandomString(int n) {

   const QString chars("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789");
   QString randomString;
   for(int i=0; i<n; ++i)
   {
       QChar nextChar = chars.at(QRandomGenerator::global()->bounded(chars.length()));
       randomString.append(nextChar);
   }
   return randomString;
}


/* ---------------------------------------------------------- */
/* --------- NiDBMoveFile ----------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Move a file into a directory using the system mv command.
 * @param f File path to move.
 * @param dir Destination directory.
 * @param m Receives an error message on failure.
 * @return true if the file was moved successfully.
 */
bool NiDBMoveFile(QString f, QString dir, QString &m) {

    QDir d;
    if (d.exists(dir)) {
        QString systemstring;
        /* quote both paths: this string is run through `sh -c`, so an unquoted
           filename containing spaces or shell metacharacters would be split or
           interpreted */
        systemstring = QString("mv %1 %2/").arg(ShellQuote(f)).arg(ShellQuote(dir));

        QString output = SystemCommand(systemstring, false).trimmed();
        if (output != "") {
            m = output;
            return false;
        }
    }
    else {
        m = QString("Directory [%1] does not exist").arg(dir);
        return false;
    }

    return true;
}


/* ---------------------------------------------------------- */
/* --------- NiDBCopyFile ----------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Copy a file into a directory using the system cp command.
 * @param f File path to copy.
 * @param dir Destination directory.
 * @param m Receives an error message on failure.
 * @return true if the file was copied successfully.
 */
bool NiDBCopyFile(QString f, QString dir, QString &m) {

    QDir d;
    if (d.exists(dir)) {
        QString systemstring;
        /* quote both paths (see NiDBMoveFile) */
        systemstring = QString("cp -u %1 %2/").arg(ShellQuote(f)).arg(ShellQuote(dir));

        QString output = SystemCommand(systemstring, false).trimmed();
        if (output != "") {
            m = output;
            return false;
        }
    }
    else {
        m = QString("Directory [%1] does not exist").arg(dir);
        return false;
    }

    return true;
}


/* ---------------------------------------------------------- */
/* --------- RenameFile ------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Rename or move a file using the system mv command.
 * @param filepathorig Original file path.
 * @param filepathnew New file path.
 * @param force If true, pass -f to mv.
 * @return true if the rename completed successfully.
 */
bool RenameFile(QString filepathorig, QString filepathnew, bool force) {

    if (filepathorig == filepathnew) {
        //WriteLog("RenameFile - old and new filename are the same");
        return true;
    }

    QString systemstring;
    /* quote both paths (see NiDBMoveFile) */
    if (force)
        systemstring = QString("mv -f %1 %2").arg(ShellQuote(filepathorig)).arg(ShellQuote(filepathnew));
    else
        systemstring = QString("mv %1 %2").arg(ShellQuote(filepathorig)).arg(ShellQuote(filepathnew));

    QString output = SystemCommand(systemstring, false).trimmed();
    /* check if there's an error message from mv */
    if (output == "")
        return true;
    else {
        //WriteLog("RenameFile() error. Running [" + systemstring + "] produced output [" + output + "]");
        return false;
    }
}


/* ---------------------------------------------------------- */
/* --------- FindAllFiles ----------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Find files matching a pattern in a directory.
 * @param dir Directory to search.
 * @param pattern Filename pattern to match.
 * @param recursive If true, search subdirectories recursively.
 * @return List of matching file paths.
 */
QStringList FindAllFiles(QString dir, QString pattern, bool recursive) {
    //if (cfg["debug"] == "1") WriteLog("Finding all files in ["+dir+"] with pattern ["+pattern+"]");

    //QString systemstring;
    //if (recursive)
    //    systemstring = QString("find %1/ -name '%2' -type f").arg(dir).arg(pattern);
    //else
    //    systemstring = QString("find %1/ -maxdepth 1 -name '%2' -type f").arg(dir).arg(pattern);

    //Print("Checkpoint A1");
    //Print(systemstring);
    //QString output = SystemCommand(systemstring, false);
    //Print("Checkpoint A2");
    //Print(output);
    //Print("Checkpoint A3");
    //output.remove(QRegularExpression("[^\\x20-\\x7E]"));
    //Print("Checkpoint A4");
    QStringList files;
    //Print("Checkpoint A5");
    //files = output.split(QRegularExpression("\n|\r\n|\r"), Qt::SkipEmptyParts);
    //Print("Checkpoint A6");

    if (recursive) {
        QDirIterator it(dir, QStringList() << pattern, QDir::Files | QDir::NoDotAndDotDot | QDir::NoSymLinks, QDirIterator::Subdirectories);
        while (it.hasNext())
            files << it.next();
    }
    else {
        QDirIterator it(dir, QStringList() << pattern, QDir::Files | QDir::NoDotAndDotDot | QDir::NoSymLinks, QDirIterator::NoIteratorFlags);
        while (it.hasNext())
            files << it.next();
    }

    return files;
}


/* ---------------------------------------------------------- */
/* --------- NiDBFindFirstFile ------------------------------ */
/* ---------------------------------------------------------- */
/**
 * @brief Find the first file matching a pattern in a directory.
 * @param dir Directory to search.
 * @param pattern Filename pattern to match.
 * @param f Receives the first matching file path.
 * @param msg Receives an error message if the directory is invalid.
 * @param recursive If true, search subdirectories recursively.
 * @return true if a matching file was found.
 */
bool NiDBFindFirstFile(QString dir, QString pattern, QString &f, QString &msg, bool recursive) {

    QDir d = QDir(dir);
    if (!d.exists()) {
        msg = "Directory [" + dir + "] does not exist";
        return false;
    }

    f = "";

    QDirIterator::IteratorFlags flags = recursive ? QDirIterator::Subdirectories : QDirIterator::NoIteratorFlags;
    QDirIterator it(dir, QStringList() << pattern, QDir::Files | QDir::NoDotAndDotDot | QDir::NoSymLinks, flags);

    QStringList matches;
    while (it.hasNext())
        matches << it.next();

    if (matches.isEmpty())
        return false;

    matches.sort();
    f = matches.first();
    return true;
}


/* ---------------------------------------------------------- */
/* --------- MoveAllFiles ----------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Move all matching files from one directory tree into another directory.
 * @param indir Directory tree to search.
 * @param pattern Filename pattern to match.
 * @param outdir Destination directory.
 * @param msg Receives any move error messages.
 * @return true if all matching files were moved successfully.
 */
bool MoveAllFiles(QString indir, QString pattern, QString outdir, QString &msg) {
    QStringList msgs;
    bool ret = true;
    QDirIterator it(indir, QStringList() << pattern, QDir::Files | QDir::NoDotAndDotDot | QDir::NoSymLinks, QDirIterator::Subdirectories);
    while (it.hasNext()) {
        QFile f(it.next());
        QString newfile = QString("%1/%2.dcm").arg(outdir).arg(GenerateRandomString(20));
        if (!f.rename(newfile)) {
            msgs << QString("Error moving [%1] to [%2]").arg(QFileInfo(f).filePath()).arg(newfile);
            ret = false;
        }
    }

    msg = msgs.join(" | ");
    return ret;
}

/* ---------------------------------------------------------- */
/* --------- FindAllDirs ------------------------------------ */
/* ---------------------------------------------------------- */
/**
 * @brief Find directories matching a pattern.
 * @param dir Directory to search.
 * @param pattern Directory-name pattern to match, or "*" if blank.
 * @param recursive If true, search subdirectories recursively.
 * @param includepath If true, return full paths instead of directory names.
 * @return List of matching directories.
 */
QStringList FindAllDirs(QString dir, QString pattern, bool recursive, bool includepath) {

    if (pattern.trimmed() == "")
        pattern = "*";

    QStringList dirs;

    if (recursive) {
        QDirIterator it(dir, QStringList() << pattern, QDir::Dirs | QDir::NoDotAndDotDot | QDir::NoSymLinks, QDirIterator::Subdirectories);
        while (it.hasNext()) {
            if (includepath)
                dirs << it.next();
            else {
                it.next();
                dirs << it.fileName();
            }
        }
    }
    else {
        QDirIterator it(dir, QStringList() << pattern, QDir::Dirs | QDir::NoDotAndDotDot | QDir::NoSymLinks);
        while (it.hasNext()) {
            if (includepath)
                dirs << it.next();
            else {
                it.next();
                dirs << it.fileName();
            }
        }
    }

    return dirs;
}


/* ---------------------------------------------------------- */
/* --------- GetDirSizeAndFileCount ------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Count files and total bytes in a directory.
 * @param dir Directory to inspect.
 * @param c Receives the number of files.
 * @param b Receives the total file size in bytes.
 * @param recurse If true, include files in subdirectories.
 */
void GetDirSizeAndFileCount(QString dir, qint64 &c, qint64 &b, bool recurse) {
    c = 0;
    b = 0;

    QDir d(dir);

    if (recurse) {
        QDirIterator it(dir, QStringList() << "*", QDir::Files | QDir::NoDotAndDotDot | QDir::NoSymLinks, QDirIterator::Subdirectories);
        while (it.hasNext()) {
            it.next();
            c++;
            b += it.fileInfo().size();
        }
    }
    else {
        QFileInfoList fl = d.entryInfoList(QDir::NoDotAndDotDot | QDir::Files);
        c = fl.size();
        for (int i=0; i < fl.size(); i++) {
            const QFileInfo finfo = fl.at(i);
            b += finfo.size();
        }
    }
}


/* ---------------------------------------------------------- */
/* --------- UnzipDirectory --------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Attempt to extract compressed files found in a directory.
 * @param dir Directory to process.
 * @param recurse If true, process compressed files in subdirectories.
 * @return Messages produced by extraction commands.
 */
QString UnzipDirectory(QString dir, bool recurse) {

    QStringList msgs;

    if (dir.trimmed() == "") {
        msgs << "Empty directory specified. Not attempting to unzip";
    }
    else {
        //msgs << "Directory before unzipping [" + dir + "] contains " + SystemCommand("ls " + dir, false);
        for (int i=0; i<3; i++) {
            QString prefix = QString("Unzipping pass [%1]: ").arg(i);
            QString maxdepth;
            if (recurse)
                maxdepth = "";
            else
                maxdepth = "-maxdepth 0";

            QStringList cmds;
            cmds << QString("cd %1; find . %2 -name '*.tar.gz' -exec tar -zxf {} \\;").arg(dir).arg(maxdepth);
            cmds << QString("cd %1; find . %2 -name '*.gz' -exec gunzip {} \\;").arg(dir).arg(maxdepth);
            cmds << QString("cd %1; find . %2 -name '*.z' -exec gunzip {} \\;").arg(dir).arg(maxdepth);
            cmds << QString("cd %1; find . %2 -iname '*.zip' -exec sh -c 'unzip -o -q -d \"${0%.*}\" \"$0\" && rm -v {}' '{}' ';'").arg(dir).arg(maxdepth);
            cmds << QString("cd %1; find . %2 -name '*.tar.bz2' -exec tar -xjf {} \\;").arg(dir).arg(maxdepth);
            cmds << QString("cd %1; find . %2 -name '*.bz2' -exec bunzip {} \\;").arg(dir).arg(maxdepth);
            cmds << QString("cd %1; find . %2 -name '*.tar' -exec tar -xf {} \\;").arg(dir).arg(maxdepth);

            foreach (QString cmd, cmds) {
                QString output;
                output = SystemCommand(cmd,false);
                if (output != "")
                    msgs << prefix + output;
            }
        }
        //msgs << "Directory after unzipping [" + dir + "] contains " + SystemCommand("ls " + dir, false);
    }

    return msgs.join('\n');
}


/* ---------------------------------------------------------- */
/* --------- GetFileChecksum -------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Calculate a cryptographic hash for a file.
 * @param fileName File path to hash.
 * @param hashAlgorithm Hash algorithm to use.
 * @return Hash bytes, or an empty QByteArray if the file cannot be read.
 */
QByteArray GetFileChecksum(const QString &fileName, QCryptographicHash::Algorithm hashAlgorithm) {
    QFile f(fileName);
    if (f.open(QFile::ReadOnly)) {
        QCryptographicHash hash(hashAlgorithm);
        if (hash.addData(&f)) {
            return hash.result();
        }
    }
    return QByteArray();
}


/* ---------------------------------------------------------- */
/* --------- RemoveNonAlphaNumericChars --------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Remove characters that are not letters, numbers, underscores, or dashes.
 * @param s Input string to sanitize.
 * @return Sanitized string.
 */
QString RemoveNonAlphaNumericChars(QString s) {
    return s.remove(QRegularExpression("[^a-zA-Z0-9_-]"));
}


/* ---------------------------------------------------------- */
/* --------- SortQStringListNaturally ----------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Sort a QStringList using natural numeric ordering.
 * @param s List to sort in place.
 */
void SortQStringListNaturally(QStringList &s) {

    if (s.size() < 2)
        return;

    QCollator coll;
    coll.setNumericMode(true);
    std::sort(s.begin(), s.end(), [&](const QString& s1, const QString& s2){ return coll.compare(s1, s2) < 0; });
}


/* ---------------------------------------------------------- */
/* --------- ParseDate -------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Parse a date string into yyyy-MM-dd format.
 * @param s Date string to parse.
 * @return Parsed date, or 0000-01-01 if no supported format matches.
 */
QString ParseDate(QString s) {
    QString d = "0000-01-01";
    QDate date;

    s.replace(":","-").replace(".","-").replace("/","-").replace("|","-").replace(",","-").replace("\\","-");

    date = QDate::fromString(s, "yyyy-MM-dd");
    if (date.isValid()) return date.toString("yyyy-MM-dd");

    date = QDate::fromString(s, "yyyy-M-d");
    if (date.isValid()) return date.toString("yyyy-MM-dd");

    date = QDate::fromString(s, "dd-MM-yy");
    if (date.isValid()) return date.toString("yyyy-MM-dd");

    date = QDate::fromString(s, "MM-yyyy");
    if (date.isValid()) return date.toString("yyyy-MM-dd");

    return d;
}


/* ---------------------------------------------------------- */
/* --------- ParseTime -------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Parse a time string into hh:mm:ss format.
 * @param s Time string to parse.
 * @return Parsed time, or 00:00:00 if no supported format matches.
 */
QString ParseTime(QString s) {
    QString t = "00:00:00";
    QTime time;

    s.replace("-",":").replace("/",":").replace("|",":").replace(",",":").replace("\\",":");

    time = QTime::fromString(s, "hh:mm:ss");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "h:m:s");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "hh:m:s");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "hh:mm:s");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "h:mm:ss");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "h:m:ss");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "hh:m:ss");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "h:mm:s");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "hh:mm");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "hh:m");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "h:mm");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "h:m");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "hh:mm:ss.zzz");
    if (time.isValid()) return time.toString("hh:mm:ss");

    time = QTime::fromString(s, "hh:mm:ss.z");
    if (time.isValid()) return time.toString("hh:mm:ss");

    return t;
}


/* ---------------------------------------------------------- */
/* --------- chmod ------------------------------------------ */
/* ---------------------------------------------------------- */
/**
 * @brief Set file permissions from a three-digit chmod-style string.
 * @param f File path to update.
 * @param perm Three-character permission string for owner, group, and others.
 * @return true if all requested permission changes succeeded.
 */
bool chmod(QString f, QString perm) {
    if (perm.size() != 3)
        return false;

    int owner    = QString(perm[0]).toInt();
    int group    = QString(perm[1]).toInt();
    int everyone = QString(perm[2]).toInt();

    QFileDevice::Permissions perms;

    switch (owner) {
        case 1: perms |= QFileDevice::ExeOwner; break;
        case 2: perms |= QFileDevice::WriteOwner; break;
        case 3: perms |= QFileDevice::ExeOwner | QFileDevice::WriteOwner; break;
        case 4: perms |= QFileDevice::ReadOwner; break;
        case 5: perms |= QFileDevice::ExeOwner | QFileDevice::ReadOwner; break;
        case 6: perms |= QFileDevice::ReadOwner | QFileDevice::WriteOwner; break;
        case 7: perms |= QFileDevice::ExeOwner | QFileDevice::WriteOwner | QFileDevice::ReadOwner; break;
    }

    switch (group) {
        case 1: perms |= QFileDevice::ExeGroup; break;
        case 2: perms |= QFileDevice::WriteGroup; break;
        case 3: perms |= QFileDevice::ExeGroup | QFileDevice::WriteGroup; break;
        case 4: perms |= QFileDevice::ReadGroup; break;
        case 5: perms |= QFileDevice::ExeGroup | QFileDevice::ReadGroup; break;
        case 6: perms |= QFileDevice::ReadGroup | QFileDevice::WriteGroup; break;
        case 7: perms |= QFileDevice::ExeGroup | QFileDevice::WriteGroup | QFileDevice::ReadGroup; break;
    }

    switch (everyone) {
        case 1: perms |= QFileDevice::ExeOther; break;
        case 2: perms |= QFileDevice::WriteOther; break;
        case 3: perms |= QFileDevice::ExeOther | QFileDevice::WriteOther; break;
        case 4: perms |= QFileDevice::ReadOther; break;
        case 5: perms |= QFileDevice::ExeOther | QFileDevice::ReadOther; break;
        case 6: perms |= QFileDevice::ReadOther | QFileDevice::WriteOther; break;
        case 7: perms |= QFileDevice::ExeOther | QFileDevice::WriteOther | QFileDevice::ReadOther; break;
    }

    return QFile::setPermissions(f, perms);
}


/* ---------------------------------------------------------- */
/* --------- JoinIntArray ----------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Join a list of integers into a string.
 * @param a Integer list to join.
 * @param glue Separator string.
 * @return Joined string.
 */
QString JoinIntArray(QList<int> a, QString glue) {
    if (a.size() == 0)
        return "";
    else if (a.size() == 1)
        return QString("%1").arg(a[0]);
    else {
        QStringList sa;
        for (int i=0; i<a.size();i++)
            sa << QString("%1").arg(a[i]);
        return sa.join(glue);
    }
}


/* ---------------------------------------------------------- */
/* --------- SplitStringArrayToInt -------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Convert a list of strings to integers.
 * @param a String list to convert.
 * @return List of integer values.
 */
QList<int> SplitStringArrayToInt(QStringList a) {
    QList<int> i;

    if (a.size() > 0) {
        foreach (QString v, a) {
            i.append(v.trimmed().toInt());
        }
    }

    return i;
}


/* ---------------------------------------------------------- */
/* --------- SplitStringArrayToDouble ----------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Convert a list of strings to doubles.
 * @param a String list to convert.
 * @return List of double values.
 */
QList<double> SplitStringArrayToDouble(QStringList a) {
    QList<double> i;

    if (a.size() > 0) {
        foreach (QString v, a) {
            i.append(v.trimmed().toDouble());
        }
    }

    return i;
}


/* ---------------------------------------------------------- */
/* --------- SplitStringToIntArray -------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Split a comma-separated string into integers.
 * @param a Comma-separated string.
 * @return List of integer values.
 */
QList<int> SplitStringToIntArray(QString a) {
    QList<int> i;

    if (a.size() > 0) {
        QStringList sl = a.split(',');
        i = SplitStringArrayToInt(sl);
    }

    return i;
}


/* ---------------------------------------------------------- */
/* --------- AppendCustomLog -------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Append a timestamped message to a custom log file.
 * @param file Log file path.
 * @param msg Message to append.
 */
void AppendCustomLog(QString file, QString msg) {
    int pid = QCoreApplication::applicationPid();

    QFile f(file);
    if (f.open(QIODevice::WriteOnly | QIODevice::Text | QIODevice::Append)) {
        QTextStream fs(&f);
        fs << QString("[%1][%2] %3\n").arg(CreateCurrentDateTime()).arg(pid).arg(msg);
        f.close();
    }
    else {
        //WriteLog("Error writing to file ["+file+"]");
    }
}


/* ---------------------------------------------------------- */
/* --------- ShellQuote ------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Quote a string for safe use as a single argument in a shell command.
 *
 * SystemCommand() runs its argument through `sh -c`, so any path interpolated
 * into that string is subject to word splitting, globbing, redirection and
 * command substitution. Wrapping the value in single quotes makes the shell
 * treat it as one literal argument.
 *
 * A literal single quote cannot appear inside a single-quoted string, so each
 * one is emitted as '\'' -- close the quote, escape a bare quote, reopen.
 *
 * Note this protects the shell, not the invoked program: a value that begins
 * with '-' is still one argument but may be read as an option by the command.
 *
 * @param s Value to quote (typically a file or directory path).
 * @return The value wrapped in single quotes, safe for `sh -c`.
 */
QString ShellQuote(QString s) {
    s.replace("'", "'\\''");
    return "'" + s + "'";
}


/* ---------------------------------------------------------- */
/* --------- ShellWords ------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Extract double-quoted words from a shell-like command string.
 * @param s String to parse.
 * @return List of quoted values without quote characters.
 */
QStringList ShellWords(QString s) {

    QStringList words;
    QRegularExpression regex("\".*?\"", QRegularExpression::CaseInsensitiveOption);
    if (s.contains(regex)) {
        QRegularExpressionMatchIterator iterator = regex.globalMatch(s);
        while (iterator.hasNext()) {
            QRegularExpressionMatch match = iterator.next();
            QString matched = match.captured(0);
            matched.remove("\"");

            if (matched.length() > 0)
                words << matched;
        }
    }
    return words;
}


/* ---------------------------------------------------------- */
/* --------- IsInt ------------------------------------------ */
/* ---------------------------------------------------------- */
/**
 * @brief Check whether a string can be converted to an integer.
 * @param s String to test.
 * @return true if the string is an integer.
 */
bool IsInt(QString s) {
    bool is = false;

    s.toInt(&is);

    if (is)
        return true;
    else
        return false;
}


/* ---------------------------------------------------------- */
/* --------- IsDouble --------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check whether a string can be converted to a double.
 * @param s String to test.
 * @return true if the string is a double.
 */
bool IsDouble(QString s) {
    bool is = false;

    s.toDouble(&is);

    if (is)
        return true;
    else
        return false;
}


/* ---------------------------------------------------------- */
/* --------- IsNumber --------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check whether a string can be converted to an integer or double.
 * @param s String to test.
 * @return true if the string is numeric.
 */
bool IsNumber(QString s) {
    if (IsInt(s) || IsDouble(s))
        return true;
    else
        return false;
}


/* ---------------------------------------------------------- */
/* --------- WrapText --------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Insert newline characters into a string at fixed column intervals.
 * @param s String to wrap.
 * @param col Column interval for inserted newlines.
 * @return Wrapped string.
 */
QString WrapText(QString s, int col) {
    for (int i = col; i <= s.size(); i+=col+1)
        s.insert(i, "\n");

    return s;
}


/* ---------------------------------------------------------- */
/* --------- ParseCSV --------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Parse a CSV string with a required header row into an indexed hash.
 *
 * This is a single-pass, RFC-4180-style scanner: quoted fields may contain commas,
 * embedded newlines, and escaped quotes (""). Excel-style CSVs with multi-line quoted
 * cells (e.g. a cell holding JSON) are parsed correctly. Requires at least one header
 * row and one data row. Typographic single quotes ("smart quotes": ' ' ‛ ′ ´) are
 * normalized to the ASCII apostrophe first.
 *
 * @note Performance: the indexedHash storage type (QHash<int, QHash<QString, QString>>)
 * still hashes each column name string once per cell when storing values. The row-index
 * hash and inner-hash lookup are hoisted to once per row, but for wide files (500+
 * columns, 500+ rows) the per-cell column-name hashing remains. A future improvement
 * would replace indexedHash with a QVector<QVector<QString>> body plus a single
 * QHash<QString,int> column-name-to-index map built from the header row, reducing
 * inner-loop access to a direct array index.
 *
 * @param csv CSV content to parse.
 * @param table Receives parsed row and column values.
 * @param columns Receives parsed lowercase column names.
 * @param msg Receives processing details and errors.
 * @return true if the CSV was parsed with the expected column count.
 */
bool ParseCSV(QString csv, indexedHash &table, QStringList &columns, QString &msg) {

    QStringList m;
    bool ret(true);

    /* normalize typographic single quotes (Excel/Word "smart quotes") to the ASCII
       apostrophe so downstream string comparisons against ' don't silently miss.
       Only the single-quote family is folded; smart double quotes are left alone
       because mapping them to " would make them act as CSV field delimiters. */
    csv.replace(QChar(0x2018), '\'')   /* ' left single quotation mark  */
       .replace(QChar(0x2019), '\'')   /* ' right single quotation mark */
       .replace(QChar(0x201B), '\'')   /* ‛ single high-reversed-9      */
       .replace(QChar(0x2032), '\'')   /* ′ prime                       */
       .replace(QChar(0x00B4), '\'');  /* ´ acute accent                */

    /* normalize line endings: collapse CRLF, then any lone CR, to a single LF. A newline
       is now exactly one character. Newlines embedded inside a quoted field are handled by
       the scanner below and are NOT treated as row terminators. */
    csv.replace("\r\n", "\n");
    csv.replace('\r', '\n');

    /* trim leading/trailing whitespace (drops any stray blank lines at the start/end) */
    csv = csv.trimmed();

    /* ---- single-pass RFC-4180 tokenizer ----
       Scan the whole input once, carrying inQuotes across the entire string. Quotes toggle
       inQuotes and are not copied into the field ("" is an escaped literal quote). Commas
       and newlines act as field/row separators only when NOT inQuotes, so a newline inside
       a quoted cell becomes part of that cell's value. */
    QList<QStringList> rows;
    QStringList currentRow;
    QString field;
    field.reserve(256);
    bool inQuotes = false;
    const int len = csv.size();
    for (int i=0; i<len; i++) {
        QChar c = csv.at(i);

        if (c == '"') {
            if (inQuotes) {
                /* peek ahead: "" is an escaped quote, not a closing quote */
                if ((i + 1 < len) && (csv.at(i + 1) == '"')) {
                    field += '"';
                    i++;
                }
                else {
                    inQuotes = false;
                }
            }
            else {
                inQuotes = true;
            }
        }
        else if ((c == ',') && (!inQuotes)) {
            currentRow << field;
            field.clear();
        }
        else if ((c == '\n') && (!inQuotes)) {
            currentRow << field;
            field.clear();
            rows << currentRow;
            currentRow.clear();
        }
        else {
            field += c;
        }
    }
    /* flush the final field/row (csv was trimmed, so there is always trailing data) */
    currentRow << field;
    rows << currentRow;

    if (rows.size() > 1) {
        /* ---- header row ---- */
        QStringList headerFields = rows.takeFirst();
        QStringList cols;
        for (const QString &c : headerFields)
            cols << QString(c).toLower().remove('"').trimmed();
        columns = cols;

        m << QString("Found [%1] columns [%2]").arg(cols.size()).arg(cols.join(","));
        /* remove the last column if it was blank, because the file contained an extra trailing comma */
        if (cols.last() == "") {
            cols.removeLast();
            m << QString("Last column was blank, removing").arg(cols.size());
        }

        qint64 numcols = cols.size();

        /* ---- data rows ---- */
        int row = 0;
        for (const QStringList &fields : rows) {
            /* skip fully blank lines (matches the old Qt::SkipEmptyParts behavior) */
            if ((fields.size() == 1) && fields.first().trimmed().isEmpty())
                continue;

            /* Bind the row's hash lazily on the first non-empty cell, preserving the
               original behavior of not creating a table entry for a row that has no
               values at all. */
            QHash<QString, QString> *rowData = nullptr;
            int col = 0;
            for (; col < fields.size(); col++) {
                QString val = fields.at(col).trimmed();
                /* guard col against the header width so a row with extra columns can't
                   index past cols[] (the mismatch is still reported below) */
                if (!val.isEmpty() && (col < cols.size())) {
                    if (!rowData) rowData = &table[row];
                    (*rowData)[cols[col]] = val;
                }
            }

            if (col != numcols) {
                m << QString("Error: row [%1] has [%2] columns, but expecting [%3] columns").arg(row+1).arg(col).arg(numcols);
                ret = false;
            }

            row++;
        }
        m << QString("Processed [%1] data rows").arg(row);
    }
    else {
        ret = false;
        m << ".csv file contained only one row. The csv must contain at least one header row and one data row";
    }

    msg = m.join("  \n");

    return ret;
}


/* ---------------------------------------------------------- */
/* --------- WriteTextFile ---------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Write text to a file.
 * @param filepath File path to write.
 * @param str Text to write.
 * @param append If true, append instead of overwriting.
 * @return true if the file was opened and written.
 */
bool WriteTextFile(QString filepath, QString str, bool append) {

    QFile f(filepath);
    if (append)
        f.open(QIODevice::WriteOnly | QIODevice::Text | QIODevice::Append);
    else
        f.open(QIODevice::WriteOnly | QIODevice::Text);

    if (f.isOpen()) {
        QTextStream fs(&f);
        fs << str;
        f.close();
        return true;
    }
    else
        return false;
}


/* ---------------------------------------------------------- */
/* --------- ReadTextFileIntoArray -------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Read a text file into a list of trimmed lines.
 * @param filepath File path to read.
 * @param ignoreEmptyLines If true, omit empty lines.
 * @return List of lines read from the file.
 */
QStringList ReadTextFileIntoArray(QString filepath, bool ignoreEmptyLines) {
    QStringList a;

    QFile inputFile(filepath);
    inputFile.open(QIODevice::ReadOnly);
    if (inputFile.isOpen()) {
        QTextStream in(&inputFile);

        QString line;
        while (in.readLineInto(&line)) {
            line = line.trimmed();
            if (ignoreEmptyLines && (line.size() == 0)) {}
            else
                a.append(line);
        }
    }

    return a;
}


/* ---------------------------------------------------------- */
/* --------- ReadTextFileIntoString ------------------------- */
/* ---------------------------------------------------------- */
QString ReadTextFileIntoString(QString filepath) {
    QFile file(filepath);

    // Open the file in ReadOnly mode. Adding Text flag fixes line breaks automatically.
    if (!file.open(QIODevice::ReadOnly | QIODevice::Text)) {
        qWarning() << "Failed to open file:" << file.errorString();
        return QString();
    }

    QTextStream in(&file);
    QString fileContent = in.readAll(); // Reads the entire file

    file.close();
    return fileContent;
}


/* ---------------------------------------------------------- */
/* --------- Mean ------------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Calculate the mean value of a list of doubles.
 * @param a Values to average.
 * @return Mean value, or 0.0 for an empty list.
 */
double Mean(QList<double> a) {
    if (a.isEmpty())
        return 0.0;

    double sum = 0.0;
    foreach( double n, a )
        sum += n;

    return sum/double(a.size());
}


/* ---------------------------------------------------------- */
/* --------- Variance --------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Calculate the sample variance of a list of doubles.
 * @param a Values to evaluate.
 * @return Sample variance, or 0.0 for an empty list.
 */
double Variance(QList<double> a) {
    if (a.isEmpty())
        return 0.0;

    double mean = Mean(a);
    double temp = 0.0;

    foreach (double d, a)
        temp += (d-mean)*(d-mean);

    return temp/(double(a.size()-1));
}


/* ---------------------------------------------------------- */
/* --------- StdDev ----------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Calculate the sample standard deviation of a list of doubles.
 * @param a Values to evaluate.
 * @return Standard deviation, or 0.0 for an empty list.
 */
double StdDev(QList<double> a) {
    if (a.isEmpty())
        return 0.0;

    return sqrt(Variance(a));
}


/* ---------------------------------------------------------- */
/* --------- BatchRenameFiles ------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Batch rename files into the NiDB archive filename format.
 * @param dir Directory containing files to rename.
 * @param seriesnum Series number to include in renamed files.
 * @param studynum Study number to include in renamed files.
 * @param uid Subject UID to include in renamed files.
 * @param numfilesrenamed Receives the number of files renamed.
 * @param msg Receives messages generated while renaming.
 * @return true if the directory was valid and processing completed.
 */
bool BatchRenameFiles(QString dir, QString seriesnum, QString studynum, QString uid, int &numfilesrenamed, QString &msg) {

    QDir d;
    if (!d.exists(dir)) {
        msg = "directory [" + dir + "] does not exist";
        return false;
    }

    numfilesrenamed = 0;
    QStringList exts;
    exts << "*.img" << "*.hdr" << "*.nii" << "*.nii.gz" << "*.json" << "*.bvec" << "*.bval";
    /* loop through all the extensions we want to rename/renumber */
    for (QString ext : exts) {
        int i = 1;
        QFile f;
        QDirIterator it(dir, QStringList() << ext, QDir::Files);

        /* get a list of files */
        QStringList files;
        while (it.hasNext()) {
            files.append(it.next());
        }
        /* sort the files */
        SortQStringListNaturally(files);

        /* rename the files */
        for (const QString &fname : files) {
            f.setFileName(fname);
            QFileInfo fi(f);
            QString newName = fi.path() + "/" + QString("%1_%2_%3_%4%5").arg(uid).arg(studynum).arg(seriesnum).arg(i,5,10,QChar('0')).arg(ext.replace("*", "", Qt::CaseInsensitive));
            msg += QString(fname + " --> " + newName);
            if (f.rename(newName))
                numfilesrenamed++;
            else
                msg += QString("\nError renaming file [" + fname + "] to [" + newName + "]");
            i++;
        }
    }

    return true;
}


/* ---------------------------------------------------------- */
/* --------- BatchRenameBIDSFiles --------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Rename converted imaging files into BIDS format.
 * @param dir Input directory containing files to rename.
 * @param bidsSubject BIDS sub label.
 * @param bidsSession BIDS ses label.
 * @param mapping BIDS mapping values used to build filenames and JSON fields.
 * @param numfilesrenamed Receives the number of files renamed.
 * @param msg Receives messages generated while renaming.
 * @return true if the directory was valid and processing completed.
 */
bool BatchRenameBIDSFiles(QString dir, QString bidsSubject, QString bidsSession, BIDSMapping mapping, int &numfilesrenamed, QString &msg) {

    //Print("Checkpoing BIDS A");
    QDir dd;
    if (!dd.exists(dir)) {
        msg = "directory [" + dir + "] does not exist";
        return false;
    }

    //Print("Checkpoing BIDS B");

    mapping.protocol.replace(QRegularExpression("[^a-zA-Z0-9]"), "");
    //Print("Checkpoing BIDS C");

    numfilesrenamed = 0;
    QStringList exts;
    //Print("Checkpoing BIDS D");

    exts << "*.img" << "*.hdr" << "*.nii" << "*.nii.gz" << "*.json" << "*.bvec" << "*.bval";
    //Print("Checkpoing BIDS E");

    /* loop through all the extensions we want to rename/renumber */
    foreach (QString ext, exts) {
        QFile f;
        QDirIterator it(dir, QStringList() << ext, QDir::Files);
        //Print("Checkpoing BIDS F");

        /* get a list of files */
        QStringList files;
        while (it.hasNext()) {
            files.append(it.next());
        }
        /* sort the files */
        SortQStringListNaturally(files);
        //Print("Checkpoing BIDS G");

        /* rename the files */
        int r = mapping.run;
        foreach (QString fname, files) {

            f.setFileName(fname);
            QFileInfo fi(f);
            QString newName;
            QString bidsSuf = mapping.bidsSuffix;

            /* special case where one series becomes two BIDS files */
            if (mapping.bidsSuffix == "magnitude1and2") {
                /* look for files ending in e1 and e2 file */
                if (fi.baseName().endsWith("_e1"))
                    bidsSuf = "magnitude1";
                if (fi.baseName().endsWith("_e2"))
                    bidsSuf = "magnitude2";
            }

            /* the order of the labels is important... task, acq, run, dir */
            QString fileBaseName = QString("%1_%2").arg(bidsSubject).arg(bidsSession);
            if (mapping.bidsTask != "")
                fileBaseName += QString("_task-%1").arg(mapping.bidsTask);
            if ((mapping.protocol != "") && (mapping.bidsIncludeAcquisition))
                fileBaseName += QString("_acq-%1").arg(mapping.protocol);
            if (r > 0)
                fileBaseName += QString("_run-%1").arg(r);
            if ((mapping.bidsEntity == "fmap") && (mapping.bidsSuffix == "epi")) /* PE direction required for fmap:epi */
                fileBaseName += QString("_dir-%1").arg(mapping.bidsPEDirection);

            newName = fi.path() + "/" + QString("%1_%2%3").arg(fileBaseName).arg(bidsSuf).arg(ext.replace("*",""));
            if (QFile::exists(newName)) {
                /* add run number if this file already exists */
                r++;

                fileBaseName = QString("%1_%2").arg(bidsSubject).arg(bidsSession);
                if (mapping.bidsTask != "")
                    fileBaseName += QString("_task-%1").arg(mapping.bidsTask);
                if ((mapping.protocol != "") && (mapping.bidsIncludeAcquisition))
                    fileBaseName += QString("_acq-%1").arg(mapping.protocol);
                if (r > 0)
                    fileBaseName += QString("_run-%1").arg(r);
                if ((mapping.bidsEntity == "fmap") && (mapping.bidsSuffix == "epi")) /* PE direction required for fmap:epi */
                    fileBaseName += QString("_dir-%1").arg(mapping.bidsPEDirection);

                newName = fi.path() + "/" + QString("%1_%2%3").arg(fileBaseName).arg(bidsSuf).arg(ext.replace("*",""));
            }

            //Print("Checkpoing BIDS H");

            msg += QString("\n" + fname + " --> " + newName);
            if (f.rename(newName))
                numfilesrenamed++;
            else
                msg += QString("\nError renaming file [" + fname + "] to [" + newName + "]\n");

            //Print("Checkpoing BIDS H 1");

            /* add IntendedFor entry to JSON file if needed */
            if (ext.endsWith(".json") && mapping.bidsIntendedForEntity != "") {
                //Print("Checkpoing BIDS H 2");
                QStringList intendedForEntityList = mapping.bidsIntendedForEntity.split(",");
                QStringList intendedForFileExtensionList = mapping.bidsIntendedForFileExtension.split(",");
                QStringList intendedForRunList = mapping.bidsIntendedForRun.split(",");
                QStringList intendedForSuffixList = mapping.bidsIntendedForSuffix.split(",");
                QStringList intendedForTaskList = mapping.bidsIntendedForTask.split(",");
                //Print("Checkpoing BIDS H 3");

                QJsonArray jsonIntendedFor;
                for (int i=0; i<intendedForEntityList.size(); i++) {
                    QString intendedForStr;
                    if (intendedForRunList.size() > 0)
                        intendedForStr = QString("bids::%1/%2/%3/%1_%2_task-%4_run-%5_%6.%7").arg(bidsSubject).arg(bidsSession).arg(intendedForEntityList[i]).arg(intendedForTaskList[i]).arg(intendedForRunList[i]).arg(intendedForSuffixList[i]).arg(intendedForFileExtensionList[i]);
                    else
                        intendedForStr = QString("bids::%1/%2/%3/%1_%2_task-%4_%5.%6").arg(bidsSubject).arg(bidsSession).arg(intendedForEntityList[i]).arg(intendedForTaskList[i]).arg(intendedForSuffixList[i]).arg(intendedForFileExtensionList[i]);
                    jsonIntendedFor.append(intendedForStr);
                }
                //Print("Checkpoing BIDS H 4");

                /* open existing JSON file */
                QFile jsonFile;
                jsonFile.setFileName(newName);
                if (!jsonFile.open(QIODevice::ReadOnly)) {
                    msg += "Error opening [" + newName + "]: " + jsonFile.errorString();
                    continue;
                }
                QByteArray jsonData = jsonFile.readAll();
                //Print("Checkpoing BIDS H 5");

                QJsonDocument d = QJsonDocument::fromJson(jsonData);
                QJsonObject root = d.object();
                //Print("Checkpoing BIDS H 6");

                /* add IntendedFor section */
                root["IntendedFor"] = jsonIntendedFor;

                /* save JSON file */
                QString j = QJsonDocument(root).toJson();
                if (!WriteTextFile(newName, j, false))
                    msg += "Error writing [" + newName + "]";

                //Print("Checkpoing BIDS H 7");
            }
            //Print("Checkpoing BIDS I");

            /* add a TaskName field to the JSON file if needed */
            if (ext.endsWith(".json") && ((mapping.bidsSuffix == "bold") || (mapping.bidsSuffix == "sbref"))) {
                QString task = mapping.bidsTask;

                /* open existing JSON file */
                QFile jsonFile;
                jsonFile.setFileName(newName);
                if (!jsonFile.open(QIODevice::ReadOnly)) {
                    msg += "Error opening [" + newName + "]: " + jsonFile.errorString();
                    continue;
                }
                QByteArray jsonData = jsonFile.readAll();

                QJsonDocument d = QJsonDocument::fromJson(jsonData);
                QJsonObject root = d.object();

                /* add IntendedFor section */
                root["TaskName"] = task;

                /* save JSON file */
                QString j = QJsonDocument(root).toJson();
                if (!WriteTextFile(newName, j, false))
                    msg += "Error writing [" + newName + "]";
            }
        }
    }
    //Print("Checkpoing BIDS J");

    return true;
}


/* ---------------------------------------------------------- */
/* --------- RenameBIDSSubjectSession ------------------------ */
/* ---------------------------------------------------------- */
/**
 * @brief Rename only the sub-/ses- labels of already BIDS-shaped filenames, leaving
 *        the rest of the filename (entities/suffix) untouched. Used when no BIDS
 *        mapping is available for a series, since the entities/suffix can't be
 *        rebuilt from an unknown mapping.
 * @param dir Directory containing files to rename.
 * @param bidsSubject BIDS sub label to substitute in (eg "sub-01").
 * @param bidsSession BIDS ses label to substitute in (eg "ses-1").
 * @param numfilesrenamed Receives the number of files renamed.
 * @param msg Receives messages generated while renaming.
 * @return true if the directory was valid and processing completed.
 */
bool RenameBIDSSubjectSession(QString dir, QString bidsSubject, QString bidsSession, int &numfilesrenamed, QString &msg) {

    QDir dd;
    if (!dd.exists(dir)) {
        msg = "directory [" + dir + "] does not exist";
        return false;
    }

    numfilesrenamed = 0;
    QStringList exts;
    exts << "*.img" << "*.hdr" << "*.nii" << "*.nii.gz" << "*.json" << "*.bvec" << "*.bval";

    static const QRegularExpression reSub("^sub-[^_.]+");
    static const QRegularExpression reSes("_ses-[^_.]+");

    foreach (QString ext, exts) {
        QDirIterator it(dir, QStringList() << ext, QDir::Files);

        QStringList files;
        while (it.hasNext())
            files.append(it.next());

        foreach (QString fname, files) {
            QFileInfo fi(fname);
            QString newBase = fi.fileName();

            newBase.replace(reSub, bidsSubject);
            if (newBase.contains(reSes))
                newBase.replace(reSes, "_" + bidsSession);

            QString newName = fi.path() + "/" + newBase;
            if (newName == fname)
                continue;

            msg += QString(fname + " --> " + newName + "\n");
            if (QFile::rename(fname, newName))
                numfilesrenamed++;
            else
                msg += QString("\nError renaming file [" + fname + "] to [" + newName + "]");
        }
    }

    return true;
}


/* ---------------------------------------------------------- */
/* --------- GetPatientAge ---------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Get patient age at the time of an imaging study in years.
 * @param PatientAgeStr DICOM patient age string.
 * @param StudyDate Study date.
 * @param PatientBirthDate Patient birth date from DICOM.
 * @return Patient age in years, using the DICOM age string or date calculation.
 */
double GetPatientAge(QString PatientAgeStr, QString StudyDate, QString PatientBirthDate) {
    double PatientAge(0.0);

    /* check if the patient age contains any characters */
    if (PatientAgeStr.contains('Y')) PatientAge = PatientAgeStr.replace("Y","").toDouble();
    if (PatientAgeStr.contains('M')) PatientAge = PatientAgeStr.replace("M","").toDouble()/12.0;
    if (PatientAgeStr.contains('W')) PatientAge = PatientAgeStr.replace("W","").toDouble()/52.0;
    if (PatientAgeStr.contains('D')) PatientAge = PatientAgeStr.replace("D","").toDouble()/365.25;

    /* fix patient age */
    if (PatientAge < 0.001) {
        QDate studydate;
        QDate dob;
        studydate = QDate::fromString(StudyDate, "yyyy-MM-dd");
        dob = QDate::fromString(PatientBirthDate, "yyyy-MM-dd");

        PatientAge = double(dob.daysTo(studydate))/365.25;
    }

    return PatientAge;
}


/* ---------------------------------------------------------- */
/* --------- DirectoryExists -------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check whether a directory path exists.
 * @param dir Directory path to check.
 * @return true if the path exists.
 */
bool DirectoryExists(QString dir) {
    QFile d(dir);
    if (d.exists())
        return true;
    else
        return false;
}


/* ---------------------------------------------------------- */
/* --------- FileExists ------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check whether a file path exists.
 * @param f File path to check.
 * @return true if the file exists.
 */
bool FileExists(QString f) {
    QFile file(f);
    if (file.exists())
        return true;
    else
        return false;
}


/* ---------------------------------------------------------- */
/* --------- FileDirectoryExists ---------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check whether the parent directory of a file path exists.
 * @param f File path whose parent directory should be checked.
 * @return true if the parent directory exists.
 */
bool FileDirectoryExists(QString f) {
    QFileInfo info(f);
    QDir d(info.absoluteDir());
    if (d.exists())
        return true;
    else
        return false;
}


/* ---------------------------------------------------------- */
/* --------- GetZipFileDetails ------------------------------ */
/* ---------------------------------------------------------- */
/**
 * @brief Get summary details and listing text from a zip file.
 * @param zippath Zip file path.
 * @param unzipsize Receives total uncompressed size.
 * @param zipsize Receives total compressed size.
 * @param compression Receives compression summary text.
 * @param numfiles Receives number of files in the archive.
 * @param filelisting Receives the raw unzip listing.
 * @return true after attempting to read the zip listing.
 */
bool GetZipFileDetails(QString zippath, qint64 &unzipsize, qint64 &zipsize, QString &compression, qint64 &numfiles, QString &filelisting) {

    /* get the contents of the zip file */
    QString systemstring = "unzip -vl " + zippath;
    filelisting = SystemCommand(systemstring, false);

    /* get the zipped, unzipped sizes & numfiles from the filecontents listing */
    QStringList lines = filelisting.split("\n");
    QString lastline = lines.last().trimmed();
    //n->WriteLog(QString("Last line of [%1] %2").arg(systemstring).arg(lastline));
    QStringList parts = lastline.trimmed().split(QRegularExpression("\\s+"), Qt::SkipEmptyParts); /* split on whitespace */
    if (parts.size() > 2) {
        unzipsize = parts[0].toLongLong();
        zipsize = parts[1].toLongLong();
        compression = parts[2];
        numfiles = parts[3].replace(" files","").toLongLong();
    }

    return true;
}


/* ---------------------------------------------------------- */
/* --------- isExecutableInstalled -------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check whether an executable can be found in the system path.
 * @param executableName Executable name to locate.
 * @return true if the executable was found.
 */
bool isExecutableInstalled(const QString &executableName) {
    QString path = QStandardPaths::findExecutable(executableName);
    return !path.isEmpty();
}


/* ---------------------------------------------------------- */
/* --------- extractBracketContent -------------------------- */
/* ---------------------------------------------------------- */
QString extractBracketContent(const QString &input) {
    int start = input.indexOf('[');
    int end = input.indexOf(']');
    if (start == -1 || end == -1 || end <= start)
        return {};
    return input.mid(start + 1, end - start - 1);
}


/* ---------------------------------------------------------- */
/* --------- extractAfterBracket ---------------------------- */
/* ---------------------------------------------------------- */
QString extractAfterBracket(const QString &input) {
    int end = input.indexOf(']');
    if (end == -1)
        return input;
    return input.mid(end + 1).trimmed();
}


/* ---------------------------------------------------------- */
/* --------- flattenJSON ------------------------------------ */
/* ---------------------------------------------------------- */
void flattenJSON(const QJsonObject &obj, QMap<QString, QString> &result, const QString &prefix)
{
    for (auto it = obj.constBegin(); it != obj.constEnd(); ++it) {
        QString key = prefix.isEmpty() ? it.key() : prefix + "_" + it.key();
        QJsonValue val = it.value();

        if (val.isObject()) {
            // Recurse into nested objects
            flattenJSON(val.toObject(), result, key);
        } else if (val.isArray()) {
            // Join array elements with ","
            QStringList items;
            for (const QJsonValue &item : val.toArray())
                items.append(item.toVariant().toString());
            result[key] = items.join(",");
        } else if (val.isNull()) {
            result[key] = "";
        } else {
            result[key] = val.toVariant().toString();
        }
    }
}


/* ---------------------------------------------------------- */
/* --------- ResizeImageFile -------------------------------- */
/* ---------------------------------------------------------- */
bool ResizeImageFile(const QString &imagePath, int maxDimension)
{
    QImage image(imagePath);
    if (image.isNull())
        return false;

    if (image.width() <= maxDimension && image.height() <= maxDimension)
        return true;

    QImage resized = image.scaled(maxDimension, maxDimension, Qt::KeepAspectRatio, Qt::SmoothTransformation);

    return resized.save(imagePath);
}


/* ---------------------------------------------------------- */
/* --------- SafeDeletePath --------------------------------- */
/* ---------------------------------------------------------- */
// Deletes `path` (file, symlink, or directory) only if it resolves to a
// location strictly inside `allowedRoot`. Both arguments must be absolute
// paths. Rejects system directories and a missing target.
// Returns true on success; false if refused or failed.
/**
 * @brief SafeDeletePath
 * @param path
 * @param allowedRoot
 * @param m
 * @return
 */
bool SafeDeletePath(const QString &path, const QString &allowedRoot, QString &m)
{
    // Require absolute paths so resolution never depends on the process's
    // current working directory.
    if (!QDir::isAbsolutePath(path) || !QDir::isAbsolutePath(allowedRoot)) {
        m = "Both path and allowedRoot must be absolute paths";
        return false;
    }

    // Canonicalize the root; must exist and be a real directory.
    const QString root = QFileInfo(allowedRoot).canonicalFilePath();
    if (root.isEmpty()) {
        m = "Allowed root does not exist: " + allowedRoot;
        return false;
    }

    // Resolve the *parent* canonically, then re-append the leaf name.
    // This collapses any symlink-escape in the directory chain while leaving
    // a leaf symlink intact, so we unlink the link rather than its target.
    QFileInfo info(path);
    const QString parent = QFileInfo(info.absolutePath()).canonicalFilePath();
    if (parent.isEmpty()) {
        m = "Parent directory does not exist: " + path;
        return false;
    }
    const QString target = QDir(parent).absoluteFilePath(info.fileName());

    // Containment: target must be strictly *below* root, never root itself.
    QString rootPrefix = root;
    if (!rootPrefix.endsWith(QLatin1Char('/')))
        rootPrefix += QLatin1Char('/');
    if (target == root || !target.startsWith(rootPrefix)) {
        m = "Refusing to delete outside allowed root: " + target;
        return false;
    }

    // Reject well-known system directories defensively, even if somehow
    // reached inside the root (e.g. root itself is misconfigured).
    static const QSet<QString> protectedPaths = {
        QStringLiteral("/"),      QStringLiteral("/bin"),
        QStringLiteral("/boot"),  QStringLiteral("/dev"),
        QStringLiteral("/etc"),   QStringLiteral("/lib"),
        QStringLiteral("/lib64"), QStringLiteral("/proc"),
        QStringLiteral("/root"),  QStringLiteral("/run"),
        QStringLiteral("/sbin"),  QStringLiteral("/sys"),
        QStringLiteral("/usr"),   QStringLiteral("/var"),
        QStringLiteral("/home"),  QDir::homePath(),
    };
    if (protectedPaths.contains(target) || protectedPaths.contains(root)) {
        m = "Refusing to delete protected path: " + target;
        return false;
    }

    // Require the target to actually exist.
    // isSymLink() is OR'd in so a broken (dangling) symlink still counts as
    // present and gets unlinked, rather than being rejected as missing.
    QFileInfo t(target);
    if (!t.exists() && !t.isSymLink()) {
        m = "Target does not exist: " + target;
        return false;
    }

    // Perform the delete. Symlink is checked first so a symlink to a
    // directory is unlinked, not recursed into.
    if (t.isSymLink() || t.isFile()) {
        if (!QFile::remove(target)) {
            m = "Failed to remove file: " + target;
            return false;
        }
        return true;
    }
    if (t.isDir()) {
        if (!QDir(target).removeRecursively()) {
            m = "Failed to remove directory: " + target;
            return false;
        }
        return true;
    }

    // Reached only for exotic types (socket, fifo, device node) inside root.
    m = "Refusing to delete unsupported file type: " + target;
    return false;
}


/* ---------------------------------------------------------- */
/* --------- SafeDeletePath (glob overload) ----------------- */
/* ---------------------------------------------------------- */
// Deletes the top-level entries of `dir` matching one or more shell globs
// (e.g. "*.img" or "*.img *.hdr *.nii *.gz"). Semantics:
//   - The glob is appended to `dir` -- it is a *filename* pattern only and must
//     NOT contain a path separator ("*/*.img" is rejected).
//   - Non-recursive: only direct children of `dir` are considered; subdirectories
//     are not descended into and are not themselves matched/deleted.
//   - One or more space-separated patterns are accepted.
// Each matched entry is deleted through the single-path SafeDeletePath() above, so
// the same containment / protected-path / symlink guarantees apply to every file.
// `dir` must be absolute and resolve inside (or equal to) `allowedRoot`.
// Returns true only if every matched entry was deleted (zero matches is success).
bool SafeDeletePath(const QString &dir, const QString &allowedRoot, const QString &glob, QString &m)
{
    // Split the glob string into individual filename patterns on whitespace.
    const QStringList patterns = glob.split(QRegularExpression("\\s+"), Qt::SkipEmptyParts);
    if (patterns.isEmpty()) {
        m = "No glob pattern supplied";
        return false;
    }
    // Filename patterns only: reject any path separator (keeps it non-recursive
    // and prevents escaping `dir`).
    for (const QString &pat : patterns) {
        if (pat.contains(QLatin1Char('/'))) {
            m = "Glob pattern must not contain a path separator: " + pat;
            return false;
        }
    }

    // `dir` and `allowedRoot` must be absolute so resolution never depends on cwd.
    if (!QDir::isAbsolutePath(dir) || !QDir::isAbsolutePath(allowedRoot)) {
        m = "Both dir and allowedRoot must be absolute paths";
        return false;
    }

    // Canonicalize both; each must exist.
    const QString root = QFileInfo(allowedRoot).canonicalFilePath();
    if (root.isEmpty()) {
        m = "Allowed root does not exist: " + allowedRoot;
        return false;
    }
    const QString cdir = QFileInfo(dir).canonicalFilePath();
    if (cdir.isEmpty()) {
        m = "Directory does not exist: " + dir;
        return false;
    }

    // `dir` must be the root itself or strictly below it. (Matched children are
    // always strictly below root, so scanning root is safe; the single-path
    // delete still refuses to remove root itself.)
    QString rootPrefix = root;
    if (!rootPrefix.endsWith(QLatin1Char('/')))
        rootPrefix += QLatin1Char('/');
    if (cdir != root && !cdir.startsWith(rootPrefix)) {
        m = "Refusing to glob-delete outside allowed root: " + cdir;
        return false;
    }

    // Non-recursive listing of matching files (and symlinks to files). Directories
    // are excluded so a matched entry can never trigger a recursive removal.
    QDir d(cdir);
    d.setNameFilters(patterns);
    const QFileInfoList entries =
        d.entryInfoList(QDir::Files | QDir::Hidden | QDir::System | QDir::NoDotAndDotDot);

    bool allok = true;
    int deleted = 0;
    QStringList errs;
    for (const QFileInfo &fi : entries) {
        QString em;
        // Delegate to the single-path overload so containment/symlink/protected
        // guards are enforced identically per file.
        if (SafeDeletePath(fi.absoluteFilePath(), allowedRoot, em))
            deleted++;
        else {
            allok = false;
            errs << em;
        }
    }

    m = QString("Deleted %1 file(s) matching [%2] in [%3]")
            .arg(deleted).arg(patterns.join(" ")).arg(cdir);
    if (!allok)
        m += "; errors: " + errs.join("; ");
    return allok;
}


/* ---------------------------------------------------------- */
/* --------- HasRecentContent ------------------------------- */
/* ---------------------------------------------------------- */
/* Returns true if anything anywhere below `dir` was modified at or after
   `cutoff`. A directory's own mtime only changes when direct children are
   added/removed, so files being written deeper in the tree do not update it;
   this walks the whole tree to catch that. Symlinked directories are not
   descended into. Stops at the first recent entry found. */
/**
 * @brief HasRecentContent
 * @param dir
 * @param cutoff
 * @return
 */
static bool HasRecentContent(const QString &dir, const QDateTime &cutoff) {
    QDirIterator it(dir, QDir::AllEntries | QDir::NoDotAndDotDot | QDir::Hidden | QDir::System, QDirIterator::Subdirectories);
    while (it.hasNext()) {
        it.next();
        if (it.fileInfo().lastModified() >= cutoff)
            return true;
    }
    return false;
}


/* ---------------------------------------------------------- */
/* --------- CountDeletable --------------------------------- */
/* ---------------------------------------------------------- */
/* Counts what deleting `p` would remove: regular files and symlinks count as
   files; bytes are the sizes of the regular files only (a symlink frees no
   data). Hidden entries are included and symlinked directories are not
   descended into, matching what SafeDeletePath() actually removes. Nothing
   is counted if `p` no longer exists. */
/**
 * @brief CountDeletable
 * @param p File, symlink, or directory
 * @param numFiles Receives the number of files/symlinks
 * @param numBytes Receives the total size of the regular files
 */
static void CountDeletable(const QString &p, qint64 &numFiles, qint64 &numBytes) {
    numFiles = 0;
    numBytes = 0;

    QFileInfo fi(p);
    if (fi.isSymLink()) {
        numFiles = 1;
        return;
    }
    if (fi.isFile()) {
        numFiles = 1;
        numBytes = fi.size();
        return;
    }
    if (!fi.isDir())
        return;

    QDirIterator it(p, QDir::Files | QDir::NoDotAndDotDot | QDir::Hidden | QDir::System, QDirIterator::Subdirectories);
    while (it.hasNext()) {
        it.next();
        QFileInfo f = it.fileInfo();
        if (f.isSymLink())
            numFiles++;
        else if (f.isFile()) {
            numFiles++;
            numBytes += f.size();
        }
    }
}


/* ---------------------------------------------------------- */
/* --------- CleanPath -------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief CleanPath Cleans a given path of files/directories older than X days
 * @param path Path to clean
 * @param days Days
 * @param numFiles Receives the number of files (including symlinks) successfully deleted
 * @param numBytes Receives the total size in bytes of the regular files successfully deleted
 * @param m Messages
 * @param nameRegex If not blank, only files/directories directly in path whose entire name matches this are cleaned
 * @return true if successful, false otherwise
 */
bool CleanPath(const QString &path, int days, qint64 &numFiles, qint64 &numBytes, QString &m, const QString &nameRegex) {

    m.clear();
    numFiles = 0;
    numBytes = 0;

    if (days < 1) {
        m = QString("days [%1] is less than 1").arg(days);
        return false;
    }

    if (path.trimmed() == "") {
        m = "path was blank";
        return false;
    }

    if (!QDir::isAbsolutePath(path)) {
        m = "["+path+"] must be an absolute path";
        return false;
    }

    /* check if the path exists on disk */
    if (!QFileInfo(path).isDir()) {
        m = "[" + path + "] does not exist or is not a directory";
        return false;
    }

    /* an invalid pattern must not fall through to cleaning everything */
    QRegularExpression nameRE("\\A(?:" + nameRegex + ")\\z");
    if (!nameRE.isValid()) {
        m = "nameRegex [" + nameRegex + "] is invalid: " + nameRE.errorString();
        return false;
    }

    QDateTime cutoffDate = QDateTime::currentDateTime().addDays(-days);
    if (!cutoffDate.isValid()) {
        m = "cutoffdate was invalid";
        return false;
    }

    /* find all files/directories in the root that are older than X days.
       QDir::System is needed so broken symlinks are listed at all */
    QDirIterator it(path, QDir::Files | QDir::NoDotAndDotDot | QDir::Dirs | QDir::Hidden | QDir::System, QDirIterator::NoIteratorFlags);

    bool ret(true);
    while (it.hasNext()) {
        it.next();
        QFileInfo fileInfo = it.fileInfo();

        if ((nameRegex != "") && !nameRE.match(fileInfo.fileName()).hasMatch())
            continue;

        bool deleteIt(false);
        if (fileInfo.isSymLink()) {
            /* broken symlinks are always removed; valid symlinks are left alone */
            deleteIt = !fileInfo.exists();
        }
        else if (fileInfo.isFile() || fileInfo.isDir()) {
            /* skip sockets/fifos/devices that QDir::System also lists */
            deleteIt = (fileInfo.lastModified() < cutoffDate);
        }

        if (deleteIt) {
            /* a directory is only old if nothing inside it is recent */
            if (fileInfo.isDir() && HasRecentContent(fileInfo.absoluteFilePath(), cutoffDate))
                continue;

            /* count before deleting, since the files are gone afterward */
            qint64 filesBefore(0), bytesBefore(0);
            CountDeletable(fileInfo.absoluteFilePath(), filesBefore, bytesBefore);

            QString m2;
            if (SafeDeletePath(fileInfo.absoluteFilePath(), path, m2)) {
                numFiles += filesBefore;
                numBytes += bytesBefore;
            }
            else {
                m += m2 + "\n";
                ret = false;

                /* a recursive directory delete can fail partway through, so
                   count only what is no longer there */
                qint64 filesAfter(0), bytesAfter(0);
                CountDeletable(fileInfo.absoluteFilePath(), filesAfter, bytesAfter);
                numFiles += qMax<qint64>(0, filesBefore - filesAfter);
                numBytes += qMax<qint64>(0, bytesBefore - bytesAfter);
            }
        }
    }

    return ret;
}


/* ---------------------------------------------------------- */
/* --------- modeString ------------------------------------- */
/* ---------------------------------------------------------- */
static QString modeString(const QFileInfo &fi) {
#ifdef Q_OS_UNIX
    struct stat st;
    if (::lstat(QFile::encodeName(fi.absoluteFilePath()).constData(), &st) == 0) {
        static const char *rwx[] = {"---","--x","-w-","-wx","r--","r-x","rw-","rwx"};
        char type = '-';
        if (S_ISDIR(st.st_mode))       type = 'd';
        else if (S_ISLNK(st.st_mode))  type = 'l';
        else if (S_ISCHR(st.st_mode))  type = 'c';
        else if (S_ISBLK(st.st_mode))  type = 'b';
        else if (S_ISFIFO(st.st_mode)) type = 'p';
        else if (S_ISSOCK(st.st_mode)) type = 's';

        QString s = QChar(type);
        s += rwx[(st.st_mode >> 6) & 7];
        s += rwx[(st.st_mode >> 3) & 7];
        s += rwx[ st.st_mode       & 7];

        if (st.st_mode & S_ISUID) s[3] = (s[3] == 'x') ? 's' : 'S';
        if (st.st_mode & S_ISGID) s[6] = (s[6] == 'x') ? 's' : 'S';
        if (st.st_mode & S_ISVTX) s[9] = (s[9] == 'x') ? 't' : 'T';
        return s;
    }
#endif
    // Portable fallback via Qt permissions
    const QFile::Permissions p = fi.permissions();
    QString s = fi.isSymLink() ? "l" : (fi.isDir() ? "d" : "-");
    s += (p & QFile::ReadOwner)  ? 'r' : '-';
    s += (p & QFile::WriteOwner) ? 'w' : '-';
    s += (p & QFile::ExeOwner)   ? 'x' : '-';
    s += (p & QFile::ReadGroup)  ? 'r' : '-';
    s += (p & QFile::WriteGroup) ? 'w' : '-';
    s += (p & QFile::ExeGroup)   ? 'x' : '-';
    s += (p & QFile::ReadOther)  ? 'r' : '-';
    s += (p & QFile::WriteOther) ? 'w' : '-';
    s += (p & QFile::ExeOther)   ? 'x' : '-';
    return s;
}


/* ---------------------------------------------------------- */
/* --------- timeString ------------------------------------- */
/* ---------------------------------------------------------- */
static QString timeString(const QDateTime &dt) {
    // ls: "MMM d HH:mm" if within ~6 months, else "MMM d  yyyy"
    const qint64 sixMonths = Q_INT64_C(15778476); // seconds
    const qint64 age = dt.secsTo(QDateTime::currentDateTime());
    const QLocale c(QLocale::C);
    if (age >= 0 && age < sixMonths)
        return c.toString(dt, "MMM ") + QString("%1").arg(dt.date().day(), 2) +
               c.toString(dt, " hh:mm");
    return c.toString(dt, "MMM ") + QString("%1").arg(dt.date().day(), 2) +
           QString("  %1").arg(dt.date().year());
}


/* ---------------------------------------------------------- */
/* --------- GetDirectoryListing ---------------------------- */
/* ---------------------------------------------------------- */
QString GetDirectoryListing(const QString &path, bool showHidden) {
    QDir dir(path);
    QDir::Filters f = QDir::AllEntries | QDir::System | QDir::NoDotAndDotDot;
    if (showHidden) f |= QDir::Hidden;

    const QFileInfoList entries = dir.entryInfoList(f, QDir::Name);

    struct Row { QString mode, links, owner, group, size, time, name; };
    QVector<Row> rows;
    rows.reserve(entries.size());

    quint64 totalBlocks = 0;
    int wL = 0, wO = 0, wG = 0, wS = 0;

    for (const QFileInfo &fi : entries) {
        Row r;
        r.mode  = modeString(fi);
        r.owner = fi.owner().isEmpty() ? QString::number(fi.ownerId()) : fi.owner();
        r.group = fi.group().isEmpty() ? QString::number(fi.groupId()) : fi.group();
        r.size  = QString::number(fi.size());
        r.links = "1";
        r.time  = timeString(fi.lastModified());
        r.name  = fi.fileName();

#ifdef Q_OS_UNIX
        struct stat st;
        if (::lstat(QFile::encodeName(fi.absoluteFilePath()).constData(), &st) == 0) {
            r.links = QString::number(static_cast<qulonglong>(st.st_nlink));
            r.size  = QString::number(static_cast<qlonglong>(st.st_size));
            totalBlocks += static_cast<quint64>(st.st_blocks);
        }
#endif
        if (fi.isSymLink())
            r.name += " -> " + fi.symLinkTarget();

        wL = qMax(wL, r.links.size());
        wO = qMax(wO, r.owner.size());
        wG = qMax(wG, r.group.size());
        wS = qMax(wS, r.size.size());
        rows.append(r);
    }

    QString out = QString("Path: %1\n").arg(path);
    out += QString("total %1\n").arg(totalBlocks / 2); // st_blocks are 512B units

    for (const Row &r : rows) {
        out += QString("%1 %2 %3 %4 %5 %6 %7\n")
        .arg(r.mode)
            .arg(r.links, wL)
            .arg(r.owner, -wO)
            .arg(r.group, -wG)
            .arg(r.size,  wS)
            .arg(r.time)
            .arg(r.name);
    }
    return out;
}