/* ------------------------------------------------------------------------------
  Squirrel squirrel.cpp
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

#include "squirrel.h"
#include "squirrelImageIO.h"
#include "utils.h"
#include "squirrel.sql.h"
#include "bit7z.hpp"
#include "bitarchivewriter.hpp"
#include "bitarchiveeditor.hpp"
#include "bitfileextractor.hpp"
#include "squirrelVersion.h"
#include "squirrelTypes.h"
#include <QCryptographicHash>
#include <QFileInfo>
#include <QCoreApplication>

/* ----- archive entry paths ----- */
/* Paths inside a package are always handled with '/' separators. 7-Zip stores '/'
   in the archive, but reports item paths with the native separator, so on Windows
   item.path() comes back with '\'. Every path read from an archive goes through
   ArchiveItemPath(), and every pattern given to bit7z's wildcard matching (which
   compares against the native item path) goes through NativeArchivePattern(). */
static QString ArchiveItemPath(const std::string &p) {
    QString path = QString::fromStdString(p);
#ifdef Q_OS_WINDOWS
    path.replace('\\', '/');
#endif
    return path;
}

static QString NativeArchivePattern(QString pattern) {
#ifdef Q_OS_WINDOWS
    pattern.replace('/', '\\');
#endif
    return pattern;
}

/* ----- bit7z progress callbacks ----- */
qint64 totalbytes(0);
double blocksize(0.0);
qint64 lastupdate(0);

bool totalArchiveSizeCallback(qint64 val) {
    totalbytes = val;
    blocksize = (double)totalbytes/100.0;
    lastupdate = 0;
    return true;
}

bool progressCallback(qint64 val) {
    if (totalbytes > 0 && val > (lastupdate+blocksize)) {
        double percent = ((double)val/(double)totalbytes)*100.0;
        utils::PrintProgress(percent/100.0);
        lastupdate = val;
    }
    return true;
}


/* ------------------------------------------------------------ */
/* ----- squirrel --------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Constructor
 * @param dbg true for debug logging
 * @param q true to turn off all output
 */
squirrel::squirrel(bool dbg, bool q)
{
    DataFormat = "nifti4dgz";
    Datetime = PartialDate::Now().ToString();
    Description = "Squirrel package";
    PackageFormat = "squirrel";
    PackageName = "Squirrel package";
    SeriesDirFormat = "orig";
    SquirrelBuild = QString("%1.%2.%3").arg(UTIL_VERSION_MAJ).arg(UTIL_VERSION_MIN).arg(UTIL_BUILD_NUM);
    SquirrelVersion = QString("%1.%2").arg(SQUIRREL_VERSION_MAJ).arg(SQUIRREL_VERSION_MIN);
    StudyDirFormat = "orig";
    SubjectDirFormat = "orig";

    debug = dbg;
    cmdLineExec = false;
    fileMode = FileMode::NewPackage;
    isOkToDelete = true;
    isValid = true;
    quickRead = true;
    quiet = q;
    writeLog = false;
    databaseUUID = QUuid::createUuid().toString(QUuid::WithoutBraces);
    Log(QString("Generated UUID [%1]").arg(databaseUUID));

    /* Writing a large package can hold more than the default 1024 file descriptors
       open at once (bit7z opens many files while compressing), so raise the soft
       limit up to the hard limit. This is process-wide and affects an embedding
       application too, which is intended. */
    long nofile = utils::RaiseOpenFileLimit();
    Debug(QString("Open file limit (RLIMIT_NOFILE soft) is [%1]").arg(nofile), __FUNCTION__);

    if (!DatabaseConnect()) {
        Log("Error connecting to database. Unable to initialize squirrel library");
        isValid = false;
    }

    if (!InitializeDatabase()) {
        Log("Error initializing database");
        isValid = false;
    }

    if (!Get7zipLibPath()) {
        /* Get7zipLibPath() logged the paths it searched; Log() alone is easy to
           miss, so print that too */
        utils::Print("7-zip library (7z.so/7z.dll) not found. Unable to initialize squirrel library");
        utils::Print("    Searched: " + p7zipSearchedPaths.join(", "));
        utils::Print("    Set SQUIRREL_7ZIP_LIB to the full path of a modern (23.01+) 7-Zip library to override");
        isValid = false;
    }

    Debug(QString("Created squirrel object."), __FUNCTION__);
    Debug("Squirrel is running in debug mode", __FUNCTION__);
}


/* ------------------------------------------------------------ */
/* ----- ~squirrel -------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Destructor
 */
squirrel::~squirrel()
{
    if ((fileMode == NewPackage) && isValid && (workingDir.size() > 22)) {
        QString m;
        if (!utils::RemoveDir(workingDir, m))
            Log(QString("Error removing working directory [%1]. Message [%2]").arg(workingDir).arg(m));
    }
    db.close();
    db = QSqlDatabase(); /* release the member handle so removeDatabase() doesn't warn about connections still in use */
    QSqlDatabase::removeDatabase(databaseUUID);

    if (debug)
        QFile::remove(QDir::tempPath() + "/" + databaseUUID + "-sqlite.db");
}


/* ---------------------------------------------------------- */
/* --------- Get7zipLibPath --------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Locate the 7-zip shared library on disk and store its path
 *
 * libsquirrel is built against the modern 7-Zip interface (bit7z with
 * BIT7Z_USE_LEGACY_IUNKNOWN=OFF), so only a modern 7-Zip (23.01+) library may be
 * loaded. The legacy p7zip 16.02 library has a different ABI and crashes inside
 * 7z.so, so its locations (/usr/libexec/p7zip, /usr/lib/p7zip) are deliberately
 * not searched. Search order:
 *   1. SQUIRREL_7ZIP_LIB environment variable (the Python wheel points it at the
 *      7z.so it ships)
 *   2. 7z.so / 7z.dll next to the executable. The squirrel and NiDB packages and
 *      the Windows installer all ship the library there.
 *   3. A system-installed modern 7-Zip
 * @return true if the library was found, false otherwise
 */
bool squirrel::Get7zipLibPath() {
    QString envLib = qEnvironmentVariable("SQUIRREL_7ZIP_LIB");
    if (!envLib.isEmpty() && QFile::exists(envLib)) {
        p7zipLibPath = envLib;
        Debug("Using 7zip library from SQUIRREL_7ZIP_LIB: " + envLib, __FUNCTION__);
        return true;
    }

#ifdef Q_OS_WINDOWS
    const QString libName = "7z.dll";
    const QStringList systemLibs = { "C:/Program Files/7-Zip/7z.dll" };
#else
    const QString libName = "7z.so";
    const QStringList systemLibs = {
        "/usr/libexec/7zip/7z.so",  /* RHEL/EPEL '7zip' package */
        "/usr/lib/7zip/7z.so"       /* Debian/Ubuntu '7zip' package */
    };
#endif

    QStringList candidates;
    QString exeDir;
    if (QCoreApplication::instance())
        exeDir = QCoreApplication::applicationDirPath();
#ifdef Q_OS_LINUX
    else
        exeDir = QFileInfo("/proc/self/exe").canonicalPath();
#endif
    if (!exeDir.isEmpty())
        candidates << exeDir + "/" + libName;
    candidates << systemLibs;

    for (const QString &lib : candidates) {
        if (QFile::exists(lib)) {
            p7zipLibPath = lib;
            Debug("Found 7zip library " + lib, __FUNCTION__);
            return true;
        }
    }

    p7zipSearchedPaths = QStringList{"$SQUIRREL_7ZIP_LIB"} + candidates;
    Log("7-zip library not found. Searched: " + p7zipSearchedPaths.join(", "));
    return false;
}


/* ---------------------------------------------------------- */
/* --------- DatabaseConnect -------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Connect to SQLite memory database
 * @return true if successful, false otherwise
 */
bool squirrel::DatabaseConnect() {

    db = QSqlDatabase::addDatabase("QSQLITE", databaseUUID);
    if (db.isValid()) {
        Log("Successfully initialized QSQLITE database");
    }
    else {
        Log(QString("Error initializing SQLite database (likely driver related) [%1]. Error [%2]").arg(db.databaseName()).arg(db.lastError().text()));
        utils::Print(QString("Error initializing SQLite database (likely driver related) [%1]. Error [%2]").arg(db.databaseName()).arg(db.lastError().text()));
        return false;
    }

    if (debug) {
        QFile::remove(QDir::tempPath() + "/" + databaseUUID + "-sqlite.db");
        db.setDatabaseName(QDir::tempPath() + "/" + databaseUUID + "-sqlite.db");
    }
    else {
        db.setDatabaseName(":memory:");
        Log("Set database name to :memory:");
    }

    if (db.open()) {
        Log(QString("Successfuly opened SQLite database [%1]").arg(db.databaseName()));
        return true;
    }
    else {
        Log(QString("Error opening SQLite database [%1]. Error [%2]").arg(db.databaseName()).arg(db.lastError().text()));
        utils::Print(QString("Error opening SQLite database [%1]. Error [%2]").arg(db.databaseName()).arg(db.lastError().text()));
        return false;
    }
}


/* ---------------------------------------------------------- */
/* --------- InitializeDatabase ----------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Initialize the SQLite database by creating necessary tables
 * @return true if successul, false otherwise
 */
bool squirrel::InitializeDatabase() {

    QSqlQuery q(QSqlDatabase::database(databaseUUID));

    /* NOTE - SQLite does not support multiple statements, so each table needs to be created individualy */

    q.prepare(tableAnalysis);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [Analysis]"); utils::Print("Error creating table [Analysis]"); return false; }

    q.prepare(tableIntervention);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [Intervention]"); utils::Print("Error creating table [Intervention]"); return false; }

    q.prepare(tableDataDictionary);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [DataDictionary]"); utils::Print("Error creating table [DataDictionary]"); return false; }

    q.prepare(tableDataDictionaryItem);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [DataDictionaryItem]"); utils::Print("Error creating table [DataDictionaryItem]"); return false; }

    q.prepare(tableExperiment);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [Experiment]"); utils::Print("Error creating table [Experiment]"); return false; }

    q.prepare(tableGroupAnalysis);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [GroupAnalysis]"); utils::Print("Error creating table [GroupAnalysis]"); return false; }

    q.prepare(tableObservation);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [Observation]"); utils::Print("Error creating table [Observation]"); return false; }

    q.prepare(tablePackage);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [Package]"); utils::Print("Error creating table [Package]"); return false; }

    q.prepare(tableParams);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [Params]"); utils::Print("Error creating table [Params]"); return false; }

    q.prepare(tablePipeline);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [Pipeline]"); utils::Print("Error creating table [Pipeline]"); return false; }

    q.prepare(tablePipelineDataStep);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [PipelineDataStep]"); utils::Print("Error creating table [PipelineDataStep]"); return false; }

    q.prepare(tableSeries);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [Series]"); utils::Print("Error creating table [Series]"); return false; }

    q.prepare(tableStudy);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [Study]"); utils::Print("Error creating table [Study]"); return false; }

    q.prepare(tableSubject);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [Subject]"); utils::Print("Error creating table [Subject]"); return false; }

    q.prepare(tableStagedFiles);
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error creating table [StagedFiles]"); utils::Print("Error creating table [StagedFiles]"); return false; }

    q.prepare("PRAGMA journal_mode=OFF");
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error setting journal_mode=OFF"); utils::Print("Error setting journal_mode=OFF"); return false; }

    q.prepare("PRAGMA synchronous=NORMAL");
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error setting synchronous=NORMAL"); utils::Print("Error setting synchronous=NORMAL"); return false; }

    q.prepare("PRAGMA page_size=65536");
    if (!utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) { Log("Error setting page_size=65536"); utils::Print("Error setting page_size=65536"); return false; }

    Debug("Successfully initialized database tables", __FUNCTION__);
    return true;
}


/* ------------------------------------------------------------ */
/* ----- GetPackagePath --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get the package path, with extension
 * @return the full path to the package
 */
QString squirrel::GetPackagePath() {

    if (fileMode == NewPackage) {
        /* if it's a new package, make sure it has a .sqrl extension */
        if (!packagePath.endsWith(".sqrl", Qt::CaseInsensitive))
            packagePath += ".sqrl";
    }

    return packagePath;
}


/* ------------------------------------------------------------ */
/* ----- ReadEmbeddedDatabase ------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Load "squirrel.db" (see WriteEmbeddedDatabase()) directly into the
 * live database, bypassing squirrel.json entirely.
 *
 * Rather than swap out the already-open :memory: connection, the extracted
 * file is ATTACHed alongside it and every table is bulk-copied, in one
 * transaction, with one "insert into main.X (cols) select cols from src.X" per
 * table - a handful of SQL statements instead of walking every JSON object and
 * Store()-ing it individually. Columns are matched by name, and any table
 * whose columns differ between the two databases rejects the whole copy.
 *
 * @return true if squirrel.db was present and loaded successfully; false if
 * there is no embedded database, or loading it failed for any reason (in
 * which case nothing has been written to the live database, and the caller
 * should fall back to the normal JSON-based read)
 */
bool squirrel::ReadEmbeddedDatabase() {
    QElapsedTimer timer;
    timer.start();

    QByteArray dbBytes;
    if (!ExtractArchiveFileToMemory(GetPackagePath(), "squirrel.db", dbBytes))
        return false;

    double extractSec = static_cast<double>(timer.elapsed()) / 1000.0;
    utils::Print(QString("Extracted embedded database in %1 sec").arg(extractSec, 0, 'f', 2));
    timer.restart();

    QString tempDbPath = QDir::tempPath() + "/" + databaseUUID + "-embedded-read.db";
    QFile::remove(tempDbPath);
    QFile tempFile(tempDbPath);
    if (!tempFile.open(QIODevice::WriteOnly)) {
        Log("Unable to write embedded database to temp file [" + tempDbPath + "]");
        return false;
    }
    tempFile.write(dbBytes);
    tempFile.close();

    QSqlDatabase dbconn = QSqlDatabase::database(databaseUUID);

    QSqlQuery qa(dbconn);
    qa.prepare(QString("ATTACH DATABASE '%1' AS src").arg(QString(tempDbPath).replace("'", "''")));
    if (!utils::SQLQuery(qa, __FUNCTION__, __FILE__, __LINE__)) {
        Log("Unable to attach embedded database [" + tempDbPath + "]");
        QFile::remove(tempDbPath);
        return false;
    }

    static const QStringList tables = {
        "Package", "Subject", "Study", "Series", "Analysis", "Observation",
        "Intervention", "Experiment", "Pipeline", "PipelineDataStep",
        "GroupAnalysis", "DataDictionary", "DataDictionaryItem", "Params", "StagedFiles"
    };

    /* column names of a table in the given schema ("main" or "src"), in order */
    auto columnsOf = [&dbconn](const QString &schema, const QString &table) {
        QStringList cols;
        QSqlQuery q(dbconn);
        if (q.exec(QString("PRAGMA %1.table_info(%2)").arg(schema, table)))
            while (q.next())
                cols << q.value("name").toString();
        return cols;
    };

    QString rejectReason;
    bool dbFullRead = false;
    QHash<QString, QString> columnLists; /* table -> quoted, comma-separated column list */

    /* Only trust squirrel.db if it was built from the squirrel.json currently in
       the archive. Anything that rewrote squirrel.json without also re-embedding
       the database (UpdateJsonHeader(), a failed WriteEmbeddedDatabase(), an
       older squirrel build) changes the hash, and the JSON is read instead. A
       full read also requires a database made from a full read, since a quick
       read has no Params, file lists, or file counts. A squirrel.db without
       these columns predates the checks and is never trusted. */
    {
        QSqlQuery qv(dbconn);
        qv.prepare("select JsonHash, FullRead from src.Package limit 1");
        if (!qv.exec() || !qv.next()) {
            rejectReason = "built by an older version of squirrel";
        }
        else {
            const QString dbHash = qv.value("JsonHash").toString();
            dbFullRead = qv.value("FullRead").toInt() == 1;
            /* a bare 64-character digest is a SHA-256 stamp from before the CRC
               fingerprint; still honored, at the cost of extracting the JSON */
            const bool legacyStamp = !dbHash.contains(':') && (dbHash.size() == 64);
            const QString jsonHash = dbHash.isEmpty() ? QString() : GetArchiveJsonHash(legacyStamp);
            if (dbHash.isEmpty() || jsonHash.isEmpty() || dbHash != jsonHash)
                rejectReason = "out of date with squirrel.json";
            else if (!quickRead && !dbFullRead)
                rejectReason = "built from a quick read, but a full read was requested";
        }
    }

    /* Every table must have exactly the same columns (by name) in both
       databases, so rows are never copied into the wrong columns after a schema
       change. Checked for all tables before anything is copied. The copy below
       names its columns explicitly, so column order doesn't matter. Also refuse
       to load into a live database that already holds rows: the embedded copy
       brings its own row IDs, and the failure cleanup below would erase them. */
    for (const QString &t : tables) {
        if (!rejectReason.isEmpty())
            break;
        const QStringList mainCols = columnsOf("main", t);
        const QStringList srcCols = columnsOf("src", t);
        QStringList mainSorted = mainCols, srcSorted = srcCols;
        for (QString &c : mainSorted) c = c.toLower();
        for (QString &c : srcSorted) c = c.toLower();
        mainSorted.sort();
        srcSorted.sort();
        if (mainCols.isEmpty() || mainSorted != srcSorted) {
            rejectReason = QString("table [%1] has a different schema than this version expects").arg(t);
            break;
        }
        QSqlQuery qe(dbconn);
        if (!qe.exec(QString("select exists(select 1 from main.%1)").arg(t)) || !qe.next() || qe.value(0).toInt() != 0) {
            rejectReason = QString("the live database already contains data (table [%1])").arg(t);
            break;
        }
        QStringList quoted;
        for (const QString &c : mainCols)
            quoted << "\"" + QString(c).replace("\"", "\"\"") + "\"";
        columnLists[t] = quoted.join(",");
    }

    if (!rejectReason.isEmpty()) {
        Log("Ignoring embedded database [squirrel.db]: " + rejectReason + ". Reading squirrel.json instead");
        /* say so on screen too: otherwise the "Extracted embedded database" line
           above is followed by a full JSON read with no explanation. Every reason
           except the live-database guard (a programming error, not a package
           problem) is fixed by rebuilding squirrel.db. */
        if (!rejectReason.startsWith("the live database"))
            utils::Print(QString("Embedded database not used (%1). Reading squirrel.json instead.\n"
                                 "  To rebuild it: squirrel modify \"%2\" --operation embeddb").arg(rejectReason).arg(GetPackagePath()));
        QSqlQuery qd(dbconn);
        qd.prepare("DETACH DATABASE src");
        utils::SQLQuery(qd, __FUNCTION__, __FILE__, __LINE__);
        QFile::remove(tempDbPath);
        return false;
    }

    /* Copy everything in one transaction. Not utils::SQLQuery(): a failure here
       is handled by falling back to the JSON read, so it's logged rather than
       printed as a SQL error. */
    bool copyOk = dbconn.transaction();
    if (!copyOk)
        Log("Unable to start transaction to load embedded database. Error [" + dbconn.lastError().text() + "]");
    for (const QString &t : tables) {
        if (!copyOk)
            break;
        QSqlQuery qc(dbconn);
        const QString &cols = columnLists[t];
        if (!qc.exec(QString("insert into main.%1 (%2) select %2 from src.%1").arg(t, cols))) {
            Log("Error copying table [" + t + "] from embedded database. Error [" + qc.lastError().text() + "]");
            copyOk = false;
        }
    }
    if (copyOk && !dbconn.commit()) {
        Log("Error committing embedded database load. Error [" + dbconn.lastError().text() + "]");
        copyOk = false;
    }

    if (!copyOk) {
        /* Leave nothing half-loaded for the JSON fallback to build on top of.
           The rollback alone isn't enough: InitializeDatabase() sets
           journal_mode=OFF, under which SQLite's ROLLBACK is undefined. So
           every table is emptied explicitly (the checks above guarantee they
           were empty before the copy), and AUTOINCREMENT counters are reset so
           the JSON read assigns the same row IDs it would have otherwise. */
        dbconn.rollback();
        for (const QString &t : tables) {
            QSqlQuery qdel(dbconn);
            if (!qdel.exec(QString("delete from main.%1").arg(t)))
                Log("Error clearing table [" + t + "] after failed embedded database load. Error [" + qdel.lastError().text() + "]");
        }
        QSqlQuery qseq(dbconn);
        qseq.exec("delete from main.sqlite_sequence");
    }

    QSqlQuery qd(dbconn);
    qd.prepare("DETACH DATABASE src");
    utils::SQLQuery(qd, __FUNCTION__, __FILE__, __LINE__);
    QFile::remove(tempDbPath);

    if (!copyOk)
        return false;

    dbFromFullRead = dbFullRead;

    double loadSec = static_cast<double>(timer.elapsed()) / 1000.0;
    utils::Print(QString("Loaded embedded database in %1 sec").arg(loadSec, 0, 'f', 2));

    /* package-level fields normally come from squirrel.json's "package" object
       (see below); the embedded database carries the same values in Package,
       which WriteEmbeddedDatabase() populates since Read() otherwise never
       touches that table. */
    QSqlQuery qpkg(dbconn);
    qpkg.prepare("select * from Package limit 1");
    if (utils::SQLQuery(qpkg, __FUNCTION__, __FILE__, __LINE__) && qpkg.next()) {
        PackageName = qpkg.value("Name").toString();
        Description = qpkg.value("Description").toString();
        Datetime = PartialDate::Normalize(qpkg.value("Datetime").toString());
        SubjectDirFormat = qpkg.value("SubjectDirFormat").toString();
        StudyDirFormat = qpkg.value("StudyDirFormat").toString();
        SeriesDirFormat = qpkg.value("SeriesDirFormat").toString();
        DataFormat = qpkg.value("PackageDataFormat").toString();
        License = qpkg.value("License").toString();
        Readme = qpkg.value("Readme").toString();
        Changes = qpkg.value("Changes").toString();
        Notes = qpkg.value("Notes").toString();
        PackageFormat = qpkg.value("PackageFormat").toString();
        SquirrelBuild = qpkg.value("SquirrelBuild").toString();
        SquirrelVersion = qpkg.value("SquirrelVersion").toString();
    }

    isValid = true;
    return true;
}


/* ------------------------------------------------------------ */
/* ----- Read ------------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Read a squirrel package. All parameters must be set first.
 * @return true if read succesful
 */
bool squirrel::Read() {

    Log(QString("Reading squirrel file [%1]").arg(GetPackagePath()));

    /* The constructor already printed why (e.g. 7-zip library not found).
       Nothing below can succeed without it, so stop here instead of piling
       on misleading follow-on errors */
    if (!isValid) {
        utils::Print("Squirrel library did not initialize. Not reading package");
        return false;
    }
    //utils::Print(QString("Reading squirrel file [%1]").arg(GetPackagePath()), __FUNCTION__);

    /* check if file exists */
    if (!utils::FileExists(GetPackagePath())) {
        Log(QString("File %1 does not exist").arg(GetPackagePath()));
        utils::Print(QString("File %1 does not exist").arg(GetPackagePath()));
        return false;
    }

    QElapsedTimer timer;
    timer.start();

    /* If the package carries a pre-built "squirrel.db" (written by
       WriteEmbeddedDatabase(), which Write()/WriteUpdate() call automatically),
       load it directly instead of parsing squirrel.json and re-inserting every
       row - on a package with hundreds of thousands of rows, that walk-and-
       insert is by far the slower path. Falls through to the normal
       JSON-based read below when squirrel.db is absent (older packages, not
       yet rewritten since this existed) or anything about loading it goes
       wrong. */
    if (useEmbeddedDb && ReadEmbeddedDatabase())
        return true;

    QByteArray jsonbytes;
    utils::Print("Extracting squirrel package header...");
    if (!ExtractArchiveFileToMemory(GetPackagePath(), "squirrel.json", jsonbytes)) {
        Log(QString("Error reading squirrel package. Unable to find squirrel.json"));
        utils::Print(QString("Error reading squirrel package. Unable to find squirrel.json"));
        return false;
    }
    else {
        Debug(QString("Extracted package header [%1]").arg(utils::HumanReadableSize(jsonbytes.size())), __FUNCTION__);
    }

    double elapsedSec = static_cast<double>(timer.elapsed())/1000.0;
    utils::Print(QString("\nExtracted package header in %1 sec").arg(elapsedSec, 0, 'f', 2));

    timer.restart();

    /* get the JSON document and root object */
    QJsonDocument d = QJsonDocument::fromJson(jsonbytes);
    QJsonObject root = d.object();

    QSqlDatabase dbconn = QSqlDatabase::database(databaseUUID);
    if (!dbconn.transaction()) {
        Log(QString("Error starting read transaction. Error [%1]").arg(dbconn.lastError().text()));
        utils::Print(QString("Error starting read transaction. Error [%1]").arg(dbconn.lastError().text()));
        return false;
    }

    /* get the package info */
    QJsonObject pkgObj = root["package"].toObject();
    Changes = pkgObj["Changes"].toString();
    DataFormat = pkgObj["DataFormat"].toString();
    Datetime = PartialDate::Normalize(pkgObj["Datetime"].toString());
    Description = pkgObj["Description"].toString();
    License = pkgObj["License"].toString();
    Notes = pkgObj["Notes"].toString();
    PackageFormat = pkgObj["PackageFormat"].toString();
    PackageName = pkgObj["PackageName"].toString();
    Readme = pkgObj["Readme"].toString();
    SeriesDirFormat = pkgObj["SeriesDirectoryFormat"].toString();
    SquirrelBuild = pkgObj["SquirrelBuild"].toString();
    SquirrelVersion = pkgObj["SquirrelVersion"].toString();
    StudyDirFormat = pkgObj["StudyDirectoryFormat"].toString();
    SubjectDirFormat = pkgObj["SubjectDirectoryFormat"].toString();

    /* get the data object, and check for any subjects */
    QJsonArray jsonSubjects;
    QJsonArray jsonGroupAnalyses;
    qint64 numSubjects;
    if (root.contains("data")) {
        QJsonValue dataVal = root.value("data");
        QJsonObject dataObj = dataVal.toObject();
        jsonSubjects = dataObj["subjects"].toArray();
        jsonGroupAnalyses = dataObj["group-analysis"].toArray();
        numSubjects = jsonSubjects.size();
        Debug(QString("Found [%1] subjects").arg(numSubjects), __FUNCTION__);
    }
    else if (root.contains("subjects")) {
        jsonSubjects = root["subjects"].toArray();
        Log(QString("NOTICE: Found [%1] subjects in the root of the JSON. (This is a slightly malformed squirrel file, but I'll accept it)").arg(jsonSubjects.size()));
    }
    else {
        Log("root JSON object does not contain 'data' or 'subjects'");
    }

    Debug(QString("TotalFileCount: [%1]").arg(root["TotalFileCount"].toInt()), __FUNCTION__);
    Debug(QString("TotalSize: [%1]").arg(root["TotalSize"].toInt()), __FUNCTION__);

    /* Prepare all bulk-insert queries once to avoid repeated SQLite statement compilation */
    QSqlQuery qSubjectInsert(dbconn);
    qSubjectInsert.prepare("insert or ignore into Subject (ID, AltIDs, GUID, DateOfBirth, Sex, Gender, Ethnicity1, Ethnicity2, EnrollmentGroup, EnrollmentStatus, Notes, SequenceNumber, VirtualPath) values (:ID, :AltIDs, :GUID, :DateOfBirth, :Sex, :Gender, :Ethnicity1, :Ethnicity2, :EnrollmentGroup, :EnrollmentStatus, :Notes, :SequenceNumber, :VirtualPath)");
    QSqlQuery qStudyInsert(dbconn);
    qStudyInsert.prepare("insert or ignore into Study (SubjectRowID, StudyNumber, Datetime, Age, Height, Weight, Modality, Description, StudyUID, VisitType, DayNumber, TimePoint, Equipment, Notes, SequenceNumber, VirtualPath) values (:SubjectRowID, :StudyNumber, :Datetime, :Age, :Height, :Weight, :Modality, :Description, :StudyUID, :VisitType, :DayNumber, :TimePoint, :Equipment, :Notes, :SequenceNumber, :VirtualPath)");
    QSqlQuery qSeriesInsert(dbconn);
    qSeriesInsert.prepare("insert or ignore into Series (StudyRowID, SeriesNumber, Datetime, SeriesUID, Description, Protocol, BidsEntity, BidsSuffix, BidsTask, BidsRun, BidsPhaseEncodingDirection, BidsExtension, Run, ExperimentRowID, Size, Files, FileCount, BehavioralSize, BehavioralFileCount, SequenceNumber, VirtualPath) values (:StudyRowID, :SeriesNumber, :Datetime, :SeriesUID, :Description, :Protocol, :BidsEntity, :BidsSuffix, :BidsTask, :BidsRun, :BidsPhaseEncodingDirection, :BidsExtension, :Run, :ExperimentRowID, :Size, :Files, :FileCount, :BehavioralSize, :BehavioralFileCount, :SequenceNumber, :VirtualPath)");
    QSqlQuery qObservationInsert(dbconn);
    qObservationInsert.prepare("insert into Observation (SubjectRowID, ObservationName, ObservationType, DateStart, DateEnd, InstrumentName, Rater, Notes, Value, Duration, DateRecordCreate, DateRecordEntry, DateRecordModify, Description, SequenceNumber) values (:SubjectRowID, :ObservationName, :ObservationType, :DateStart, :DateEnd, :InstrumentName, :Rater, :Notes, :Value, :Duration, :DateRecordCreate, :DateRecordEntry, :DateRecordModify, :Description, (select coalesce(max(SequenceNumber), 0) + 1 from Observation where SubjectRowID = :SeqSubjectRowID))");
    QSqlQuery qInterventionInsert(dbconn);
    qInterventionInsert.prepare("insert into Intervention (SubjectRowID, InterventionName, DateStart, DateEnd, DateRecordCreate, DateRecordEntry, DateRecordModify, DoseString, DoseAmount, DoseFrequency, AdministrationRoute, InterventionClass, DoseKey, DoseUnit, FrequencyModifier, FrequencyValue, FrequencyUnit, Description, Rater, Notes, SequenceNumber) values (:SubjectRowID, :InterventionName, :DateStart, :DateEnd, :DateRecordCreate, :DateRecordEntry, :DateRecordModify, :DoseString, :DoseAmount, :DoseFrequency, :AdministrationRoute, :InterventionClass, :DoseKey, :DoseUnit, :FrequencyModifier, :FrequencyValue, :FrequencyUnit, :Description, :Rater, :Notes, (select coalesce(max(SequenceNumber), 0) + 1 from Intervention where SubjectRowID = :SeqSubjectRowID))");

    /* For a full (non-quick) read, open the archive ONCE and cache every params.json
       and the per-series file listing. Doing this per series re-opens the archive
       thousands of times, which is O(N^2) and can take tens of minutes on a large
       package (see PreloadArchiveForRead). */
    QHash<QString, QByteArray> preloadedParams;
    QHash<QString, QStringList> preloadedSeriesFiles;
    if (!quickRead) {
        QString pm;
        utils::Print("Indexing package contents...");
        if (!PreloadArchiveForRead(preloadedParams, preloadedSeriesFiles, pm))
            Log("Warning: unable to preload archive contents [" + pm + "]");
    }

    /* read all pipelines. These are read before the subjects so analyses can be linked to their pipeline */
    QJsonArray jsonPipelines;
    jsonPipelines = root["pipelines"].toArray();
    Debug(QString("Reading [%1] pipelines").arg(jsonPipelines.size()), __FUNCTION__);
    for (const auto &v : jsonPipelines) {
        QJsonObject jsonPipeline = v.toObject();
        squirrelPipeline sqrlPipeline(databaseUUID);

        sqrlPipeline.ClusterEngine = jsonPipeline["ClusterEngine"].toString();
        sqrlPipeline.ClusterMaxWallTime = jsonPipeline["ClusterMaxWallTime"].toInt();
        sqrlPipeline.ClusterMemory = jsonPipeline["ClusterMemory"].toInt();
        sqrlPipeline.ClusterNumberConcurrentAnalyses = jsonPipeline["ClusterNumberConcurrentAnalyses"].toInt();
        sqrlPipeline.ClusterNumberCores = jsonPipeline["ClusterNumberCores"].toInt();
        sqrlPipeline.ClusterQueue = jsonPipeline["ClusterQueue"].toString();
        sqrlPipeline.ClusterSubmitDelay = jsonPipeline["ClusterSubmitDelay"].toInt();
        sqrlPipeline.ClusterSubmitHost = jsonPipeline["ClusterSubmitHost"].toString();
        sqrlPipeline.ClusterUser = jsonPipeline["ClusterUser"].toString();
        sqrlPipeline.PipelineAnalysisLevel = jsonPipeline["PipelineAnalysisLevel"].toInt();
        sqrlPipeline.PipelineCreateDate = PartialDate::Normalize(jsonPipeline["PipelineCreateDate"].toString());
        sqrlPipeline.PipelineDescription = jsonPipeline["PipelineDescription"].toString();
        sqrlPipeline.PipelineDirectory = jsonPipeline["PipelineDirectory"].toString();
        sqrlPipeline.PipelineDirectoryStructure = jsonPipeline["PipelineDirectoryStructure"].toString();
        sqrlPipeline.PipelineName = jsonPipeline["PipelineName"].toString();
        sqrlPipeline.PipelineNotes = jsonPipeline["PipelineNotes"].toString();
        sqrlPipeline.PipelineResultScript = jsonPipeline["PipelineResultScript"].toString();
        /* primary and secondary scripts are written as files in the pipeline directory. Older packages stored them in the JSON */
        QByteArray scriptBytes;
        if (ExtractArchiveFileToMemory(GetPackagePath(), QString("pipelines/%1/primaryScript.sh").arg(sqrlPipeline.PipelineName), scriptBytes))
            sqrlPipeline.PipelinePrimaryScript = QString::fromUtf8(scriptBytes);
        else
            sqrlPipeline.PipelinePrimaryScript = jsonPipeline["PipelinePrimaryScript"].toString();
        scriptBytes.clear();
        if (ExtractArchiveFileToMemory(GetPackagePath(), QString("pipelines/%1/secondaryScript.sh").arg(sqrlPipeline.PipelineName), scriptBytes))
            sqrlPipeline.PipelineSecondaryScript = QString::fromUtf8(scriptBytes);
        else
            sqrlPipeline.PipelineSecondaryScript = jsonPipeline["PipelineSecondaryScript"].toString();
        sqrlPipeline.PipelineVersion = jsonPipeline["PipelineVersion"].toInt();
        sqrlPipeline.SearchDependencyLevel = jsonPipeline["SearchDependencyLevel"].toString();
        sqrlPipeline.SearchDependencyLinkType = jsonPipeline["SearchDependencyLinkType"].toString();
        sqrlPipeline.SearchGroup = jsonPipeline["SearchGroup"].toString();
        sqrlPipeline.SearchGroupType = jsonPipeline["SearchGroupType"].toString();
        sqrlPipeline.SearchParentPipelines = jsonPipeline["SearchParentPipelines"].toString().split(",");
        sqrlPipeline.SetupDataCopyMethod = jsonPipeline["SetupDataCopyMethod"].toString();
        sqrlPipeline.SetupDependencyDirectory = jsonPipeline["SetupDependencyDirectory"].toString();
        sqrlPipeline.SetupTempDirectory = jsonPipeline["SetupTempDirectory"].toString();
        sqrlPipeline.flags.SetupUseProfile = jsonPipeline.contains("FlagSetupUseProfile") ? jsonPipeline["FlagSetupUseProfile"].toBool() : jsonPipeline["SetupUseProfile"].toBool();
        sqrlPipeline.flags.SetupUseTempDirectory = jsonPipeline.contains("FlagSetupUseTempDirectory") ? jsonPipeline["FlagSetupUseTempDirectory"].toBool() : jsonPipeline["SetupUseTempDirectory"].toBool();

        QJsonArray jsonCompleteFiles;
        jsonCompleteFiles = jsonPipeline["PipelineCompleteFiles"].toArray();
        for (const auto &v : jsonCompleteFiles) {
            sqrlPipeline.PipelineCompleteFiles.append(v.toString());
        }

        /* read the pipeline data steps */
        QJsonArray jsonDataSteps;
        jsonDataSteps = jsonPipeline.contains("data-steps") ? jsonPipeline["data-steps"].toArray() : jsonPipeline["dataSteps"].toArray();
        for (const auto &v : jsonDataSteps) {
            QJsonObject jsonDataStep = v.toObject();
            dataStep ds;
            ds.ExportBehavioralDirectoryFormat = jsonDataStep["ExportBehavioralDirectoryFormat"].toString();
            ds.ExportBehavioralDirectoryName = jsonDataStep["ExportBehavioralDirectoryName"].toString();
            ds.ExportDataFormat = jsonDataStep["ExportDataFormat"].toString();
            ds.ExportSubDirectoryName = jsonDataStep["ExportSubDirectoryName"].toString();
            ds.SearchAssociationType = jsonDataStep["SearchAssociationType"].toString();
            ds.SearchDataLevel = jsonDataStep["SearchDataLevel"].toString();
            ds.SearchImageType = jsonDataStep["SearchImageType"].toString();
            ds.SearchModality = jsonDataStep["SearchModality"].toString();
            ds.SearchNumberBOLDreps = jsonDataStep["SearchNumberBOLDreps"].toString();
            ds.SearchNumberImagesCriteria = jsonDataStep["SearchNumberImagesCriteria"].toString();
            ds.SearchProtocol = jsonDataStep["SearchProtocol"].toString();
            ds.SearchSeriesCriteria = jsonDataStep["SearchSeriesCriteria"].toString();
            ds.StepNumber = jsonDataStep["StepNumber"].toInt();
            ds.flags.ExportGzip = jsonDataStep["FlagExportGzip"].toBool();
            ds.flags.ExportPreserveSeriesNumber = jsonDataStep["FlagExportPreserveSeriesNumber"].toBool();
            ds.flags.ExportWritePhaseDirectory = jsonDataStep["FlagExportWritePhaseDirectory"].toBool();
            ds.flags.ExportWriteSeriesDirectory = jsonDataStep["FlagExportWriteSeriesDirectory"].toBool();
            ds.flags.IsEnabled = jsonDataStep["FlagIsEnabled"].toBool();
            ds.flags.IsOptional = jsonDataStep["FlagIsOptional"].toBool();
            ds.flags.IsPrimaryProtocol = jsonDataStep["FlagIsPrimaryProtocol"].toBool();
            sqrlPipeline.dataSteps.append(ds);
        }
        sqrlPipeline.Store();
    }

    /* loop through and read any subjects */
    utils::Print(QString("\nReading %1 subjects...").arg(jsonSubjects.size()));
    qint64 i(0);
    for (const auto &a : jsonSubjects) {
        i++;
        Debug(QString("Reading subject %1 of %2 - %3").arg(i).arg(jsonSubjects.size()).arg(QDateTime::currentDateTime().toString("yyyy/MM/dd hh:mm:ss.zzz")));
        //utils::Print(QString("Reading subject %1 of %2 - %3").arg(i).arg(jsonSubjects.size()).arg(QDateTime::currentDateTime().toString("yyyy/MM/dd hh:mm:ss.zzz")), __FUNCTION__);
        utils::PrintProgress((double)i/(double)jsonSubjects.size());

        QJsonObject jsonSubject = a.toObject();

        squirrelSubject sqrlSubject(databaseUUID);
        sqrlSubject.ID = jsonSubject["SubjectID"].toString();
        sqrlSubject.AlternateIDs = jsonSubject["AlternateIDs"].toVariant().toStringList();
        sqrlSubject.GUID = jsonSubject["GUID"].toString();
        sqrlSubject.DateOfBirth = PartialDate::Normalize(jsonSubject["DateOfBirth"].toString());
        sqrlSubject.Sex = jsonSubject["Sex"].toString();
        sqrlSubject.Gender = jsonSubject["Gender"].toString();
        sqrlSubject.EnrollmentGroup = jsonSubject["EnrollmentGroup"].toString();
        sqrlSubject.EnrollmentStatus = jsonSubject["EnrollmentStatus"].toString();
        sqrlSubject.Ethnicity1 = jsonSubject["Ethnicity1"].toString();
        sqrlSubject.Ethnicity2 = jsonSubject["Ethnicity2"].toString();
        sqrlSubject.Notes = jsonSubject["Notes"].toString();
        sqrlSubject.Store(qSubjectInsert);
        qint64 subjectRowID = sqrlSubject.GetObjectID();

        //Log(QString("Reading subject [%1]").arg(sqrlSubject.ID), __FUNCTION__);

        /* loop through and read all studies */
        QJsonArray jsonStudies = jsonSubject["studies"].toArray();
        for (const auto &b : jsonStudies) {
            QJsonObject jsonStudy = b.toObject();
            squirrelStudy sqrlStudy(databaseUUID);

            sqrlStudy.AgeAtStudy = jsonStudy["AgeAtStudy"].toDouble();
            sqrlStudy.DateTime = PartialDate::Normalize(jsonStudy["StudyDatetime"].toString());
            sqrlStudy.DayNumber = jsonStudy["DayNumber"].toInt();
            sqrlStudy.Description = jsonStudy["Description"].toString();
            sqrlStudy.Equipment = jsonStudy["Equipment"].toString();
            sqrlStudy.Height = jsonStudy["Height"].toDouble();
            sqrlStudy.Modality = jsonStudy["Modality"].toString();
            sqrlStudy.Notes = jsonStudy["Notes"].toString();
            sqrlStudy.StudyNumber = jsonStudy["StudyNumber"].toInt();
            sqrlStudy.StudyUID = jsonStudy["StudyUID"].toString();
            sqrlStudy.TimePoint = jsonStudy["TimePoint"].toInt();
            sqrlStudy.VisitType = jsonStudy["VisitType"].toString();
            sqrlStudy.Weight = jsonStudy["Weight"].toDouble();
            sqrlStudy.subjectRowID = subjectRowID;
            sqrlStudy.Store(qStudyInsert);
            qint64 studyRowID = sqrlStudy.GetObjectID();

            Debug(QString("Reading study [%1][%2]").arg(sqrlSubject.ID).arg(sqrlStudy.StudyNumber), __FUNCTION__);

            /* loop through and read all series */
            QJsonArray jsonSeries = jsonStudy["series"].toArray();
            for (const auto &c : jsonSeries) {
                QJsonObject jsonSeries = c.toObject();
                squirrelSeries sqrlSeries(databaseUUID);

                sqrlSeries.BidsEntity = jsonSeries["BidsEntity"].toString();
                sqrlSeries.BidsExtension = jsonSeries["BidsExtension"].toString();
                sqrlSeries.BidsPhaseEncodingDirection = jsonSeries["BidsPhaseEncodingDirection"].toString();
                sqrlSeries.BidsRun = jsonSeries["BidsRun"].toString();
                sqrlSeries.BidsSuffix = jsonSeries["BidsSuffix"].toString();
                sqrlSeries.BidsTask = jsonSeries["BidsTask"].toString();
                sqrlSeries.BehavioralFileCount = jsonSeries["BehavioralFileCount"].toInteger();
                sqrlSeries.BehavioralSize = jsonSeries["BehavioralSize"].toInteger();
                sqrlSeries.DateTime = PartialDate::Normalize(jsonSeries["SeriesDatetime"].toString());
                sqrlSeries.Description = jsonSeries["Description"].toString();
                sqrlSeries.FileCount = jsonSeries["FileCount"].toInteger();
                sqrlSeries.Protocol = jsonSeries["Protocol"].toString();
                sqrlSeries.SeriesNumber = jsonSeries["SeriesNumber"].toInteger();
                sqrlSeries.SeriesUID = jsonSeries["SeriesUID"].toString();
                sqrlSeries.Size = jsonSeries["Size"].toInteger();
                sqrlSeries.studyRowID = studyRowID;

                Debug(QString("Reading series [%1][%2][%3]").arg(sqrlSubject.ID).arg(sqrlStudy.StudyNumber).arg(sqrlSeries.SeriesNumber), __FUNCTION__);

                if (!quickRead) {
                    /* read any params from the data/Subject/Study/Series/params.json file */
                    QString parms;
                    QString paramsfilepath;
                    QString seriesPath;
                    /* archive paths use '/' on every platform (see ArchiveItemPath) */
                    seriesPath = QString("data/%1/%2/%3").arg(sqrlSubject.ID).arg(sqrlStudy.StudyNumber).arg(sqrlSeries.SeriesNumber);
                    paramsfilepath = seriesPath + "/params.json";
                    if (preloadedParams.contains(paramsfilepath)) {
                        parms = QString::fromUtf8(preloadedParams.value(paramsfilepath));
                        sqrlSeries.params = ReadParamsFile(parms);
                        Debug(QString("Read params file [%1]. series.params contains [%2] items").arg(paramsfilepath).arg(sqrlSeries.params.size()));
                    }
                    else {
                        Log("Unable to read params file [" + paramsfilepath + "]");
                    }

                    /* get file listing (from the single preloaded archive index) */
                    QStringList files = preloadedSeriesFiles.value(seriesPath);
                    Debug(QString("archiveSeriesPath [%1] found [%2] files [%3]").arg(seriesPath).arg(files.size()).arg(files.join(",")));
                    sqrlSeries.files = files;
                    sqrlSeries.FileCount = files.size();
                }

                sqrlSeries.Store(qSeriesInsert);
            }

            /* loop through and read all analyses */
            QJsonArray jsonAnalyses = jsonStudy["analyses"].toArray();
            for (const auto &d : jsonAnalyses) {
                QJsonObject jsonAnalysis = d.toObject();
                squirrelAnalysis sqrlAnalysis(databaseUUID);
                sqrlAnalysis.AnalysisName = jsonAnalysis["AnalysisName"].toString();
                sqrlAnalysis.DateClusterEnd = PartialDate::Normalize(jsonAnalysis["DateClusterEnd"].toString());
                sqrlAnalysis.DateClusterStart = PartialDate::Normalize(jsonAnalysis["DateClusterStart"].toString());
                sqrlAnalysis.DateEnd = PartialDate::Normalize(jsonAnalysis["DateEnd"].toString());
                sqrlAnalysis.DateStart = PartialDate::Normalize(jsonAnalysis["DateStart"].toString());
                sqrlAnalysis.Hostname = jsonAnalysis["Hostname"].toString();
                sqrlAnalysis.StatusMessage = jsonAnalysis["StatusMessage"].toString();
                sqrlAnalysis.PipelineName = jsonAnalysis["PipelineName"].toString();
                sqrlAnalysis.PipelineVersion = jsonAnalysis["PipelineVersion"].toInt();
                sqrlAnalysis.RunTime = jsonAnalysis["RunTime"].toInteger();
                sqrlAnalysis.SeriesCount = jsonAnalysis["SeriesCount"].toInt();
                sqrlAnalysis.SetupTime = jsonAnalysis["SetupTime"].toInteger();
                sqrlAnalysis.Size = jsonAnalysis["Size"].toInteger();
                sqrlAnalysis.FileCount = jsonAnalysis["FileCount"].toInteger();
                sqrlAnalysis.Status = jsonAnalysis["Status"].toString();
                sqrlAnalysis.Successful = jsonAnalysis["Successful"].toBool();
                sqrlAnalysis.studyRowID = studyRowID;
                sqrlAnalysis.Store();

                Debug(QString("Added analysis [%1]").arg(sqrlAnalysis.PipelineName), __FUNCTION__);
            }
        }

        /* read all observations */
        QJsonArray jsonObservations = jsonSubject["observations"].toArray();
        Debug(QString("Reading [%1] observations").arg(jsonObservations.size()), __FUNCTION__);
        for (const auto &e : jsonObservations) {
            QJsonObject jsonObservation = e.toObject();
            squirrelObservation sqrlObservation(databaseUUID);
            sqrlObservation.DateEnd = PartialDate::Normalize(jsonObservation["DateEnd"].toString());
            sqrlObservation.DateStart = PartialDate::Normalize(jsonObservation["DateStart"].toString());
            sqrlObservation.DateRecordCreate = PartialDate::Normalize(jsonObservation["DateRecordCreate"].toString());
            sqrlObservation.DateRecordEntry = PartialDate::Normalize(jsonObservation["DateRecordEntry"].toString());
            sqrlObservation.DateRecordModify = PartialDate::Normalize(jsonObservation["DateRecordModify"].toString());
            sqrlObservation.Description = jsonObservation["Description"].toString();
            sqrlObservation.Duration = jsonObservation["Duration"].toDouble();
            sqrlObservation.InstrumentName = jsonObservation["InstrumentName"].toString();
            sqrlObservation.ObservationName = jsonObservation["ObservationName"].toString();
            sqrlObservation.ObservationType = jsonObservation["ObservationType"].toString();
            sqrlObservation.Notes = jsonObservation["Notes"].toString();
            sqrlObservation.Rater = jsonObservation["Rater"].toString();
            sqrlObservation.Value = jsonObservation["Value"].toString();
            sqrlObservation.subjectRowID = subjectRowID;
            sqrlObservation.Store(qObservationInsert);
        }

        /* read all interventions. Older packages used the key 'Interventions' and the DateStart/DateEnd variable names */
        QJsonArray jsonInterventions = jsonSubject.contains("interventions") ? jsonSubject["interventions"].toArray() : jsonSubject["Interventions"].toArray();
        Debug(QString("Reading [%1] interventions").arg(jsonInterventions.size()), __FUNCTION__);
        for (const auto &f : jsonInterventions) {
            QJsonObject jsonIntervention = f.toObject();
            squirrelIntervention sqrlIntervention(databaseUUID);
            sqrlIntervention.DateEnd = PartialDate::Normalize(jsonIntervention.contains("DateInterventionEnd") ? jsonIntervention["DateInterventionEnd"].toString() : jsonIntervention["DateEnd"].toString());
            sqrlIntervention.DateRecordCreate = PartialDate::Normalize(jsonIntervention["DateRecordCreate"].toString());
            sqrlIntervention.DateRecordEntry = PartialDate::Normalize(jsonIntervention["DateRecordEntry"].toString());
            sqrlIntervention.DateRecordModify = PartialDate::Normalize(jsonIntervention["DateRecordModify"].toString());
            sqrlIntervention.DateStart = PartialDate::Normalize(jsonIntervention.contains("DateInterventionStart") ? jsonIntervention["DateInterventionStart"].toString() : jsonIntervention["DateStart"].toString());
            sqrlIntervention.Description = jsonIntervention["Description"].toString();
            sqrlIntervention.DoseAmount = jsonIntervention["DoseAmount"].toDouble();
            sqrlIntervention.DoseFrequency = jsonIntervention["DoseFrequency"].toString();
            sqrlIntervention.DoseKey = jsonIntervention["DoseKey"].toString();
            sqrlIntervention.DoseString = jsonIntervention["DoseString"].toString();
            sqrlIntervention.DoseUnit = jsonIntervention["DoseUnit"].toString();
            sqrlIntervention.FrequencyModifier = jsonIntervention["FrequencyModifier"].toString();
            sqrlIntervention.FrequencyUnit = jsonIntervention["FrequencyUnit"].toString();
            sqrlIntervention.FrequencyValue = jsonIntervention["FrequencyValue"].toDouble();
            sqrlIntervention.InterventionClass = jsonIntervention["InterventionClass"].toString();
            sqrlIntervention.InterventionName = jsonIntervention["InterventionName"].toString();
            sqrlIntervention.Notes = jsonIntervention["Notes"].toString();
            sqrlIntervention.Rater = jsonIntervention["Rater"].toString();
            sqrlIntervention.AdministrationRoute = jsonIntervention["AdministrationRoute"].toString();
            sqrlIntervention.subjectRowID = subjectRowID;
            sqrlIntervention.Store(qInterventionInsert);
        }
    }

    /* read all group analyses */
    Debug(QString("Reading [%1] group analyses").arg(jsonGroupAnalyses.size()), __FUNCTION__);
    for (const auto &g : jsonGroupAnalyses) {
        QJsonObject jsonGroupAnalysis = g.toObject();
        squirrelGroupAnalysis sqrlGroupAnalysis(databaseUUID);

        sqrlGroupAnalysis.GroupAnalysisName = jsonGroupAnalysis["GroupAnalysisName"].toString();
        sqrlGroupAnalysis.DateTime = PartialDate::Normalize(jsonGroupAnalysis["Datetime"].toString());
        sqrlGroupAnalysis.Description = jsonGroupAnalysis["Description"].toString();
        sqrlGroupAnalysis.Notes = jsonGroupAnalysis["Notes"].toString();
        sqrlGroupAnalysis.FileCount = jsonGroupAnalysis["FileCount"].toInteger();
        sqrlGroupAnalysis.Size = jsonGroupAnalysis["Size"].toInteger();
        sqrlGroupAnalysis.Store();
    }

    /* read all data dictionaries */
    QJsonArray jsonDataDictionaries = root["data-dictionaries"].toArray();
    Debug(QString("Reading [%1] data dictionaries").arg(jsonDataDictionaries.size()), __FUNCTION__);
    for (const auto &d : jsonDataDictionaries) {
        QJsonObject jsonDataDictionary = d.toObject();
        squirrelDataDictionary sqrlDataDictionary(databaseUUID);

        sqrlDataDictionary.DataDictionaryName = jsonDataDictionary["DataDictionaryName"].toString();
        sqrlDataDictionary.FileCount = jsonDataDictionary["FileCount"].toInteger();
        sqrlDataDictionary.Size = jsonDataDictionary["Size"].toInteger();
        for (const auto &v : jsonDataDictionary["data-dictionary-items"].toArray()) {
            QJsonObject jsonItem = v.toObject();
            dataDictionaryItem item;
            item.VariableType = jsonItem["VariableType"].toString();
            item.VariableName = jsonItem["VariableName"].toString();
            item.VariableDescription = jsonItem["VariableDescription"].toString();
            item.KeyValueMapping = jsonItem["KeyValueMapping"].toString();
            item.ExpectedTimepoints = jsonItem["ExpectedTimepoints"].toInt();
            item.RangeLow = jsonItem["RangeLow"].toDouble();
            item.RangeHigh = jsonItem["RangeHigh"].toDouble();
            sqrlDataDictionary.dictItems.append(item);
        }
        sqrlDataDictionary.Store();
    }

    /* read all experiments */
    QJsonArray jsonExperiments;
    jsonExperiments = root["experiments"].toArray();
    Debug(QString("Reading [%1] experiments").arg(jsonExperiments.size()), __FUNCTION__);
    for (const auto &g : jsonExperiments) {
        QJsonObject jsonExperiment = g.toObject();
        squirrelExperiment sqrlExperiment(databaseUUID);

        sqrlExperiment.ExperimentName = jsonExperiment["ExperimentName"].toString();
        sqrlExperiment.FileCount = jsonExperiment["FileCount"].toInteger();
        sqrlExperiment.Size = jsonExperiment["Size"].toInteger();
        sqrlExperiment.Store();
    }


    /* sequence numbers aren't stored in squirrel.json; they are derived from the IDs
       and numbers, the same way the writers assign them. Packages using the 'seq'
       directory format need them to find their data */
    ResequenceAll();

    if (!dbconn.commit()) {
        Log(QString("Error committing read transaction. Error [%1]").arg(dbconn.lastError().text()));
        utils::Print(QString("Error committing read transaction. Error [%1]").arg(dbconn.lastError().text()));
        dbconn.rollback();
        return false;
    }

    dbFromFullRead = !quickRead;

    elapsedSec = static_cast<double>(timer.elapsed())/1000.0;
    utils::Print(QString("Reading package took %1 sec").arg(elapsedSec, 0, 'f', 2));

    return true;
}


/* ------------------------------------------------------------ */
/* ----- Write ------------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Write a squirrel package. All parameters should be set first
 * @param writeLog true if logfile should be written
 * @return true if successfuly written, false otherwise
 */
bool squirrel::Write() {

    /* create the log file */
    QFileInfo finfo(GetPackagePath());
    logfile = QString(finfo.absolutePath() + "/squirrel-" + utils::CreateLogDate() + ".log");

    //PrintPackage();

    if (fileMode == NewPackage) {
        MakeTempDir(workingDir);
        Log(QString("Writing NEW squirrel package [%1]").arg(GetPackagePath()));
        Debug(QString("Writing NEW squirrel package. Working directory [%1]  packagePath [%2]").arg(workingDir).arg(GetPackagePath()));
    }
    else {
        Log(QString("Updating existing squirrel package [%1]").arg(GetPackagePath()));
    }

    pairList stagedFiles;

    /* ----- 1) Write data. And set the relative paths in the objects ----- */
    /* iterate through subjects */
    QSqlDatabase writeDbconn = QSqlDatabase::database(databaseUUID);
    if (!writeDbconn.transaction())
        Log(QString("Warning: could not start write transaction: %1").arg(writeDbconn.lastError().text()));
    QList<squirrelSubject> subjects = GetSubjectList();
    for (auto &subject : subjects) {
        qint64 subjectRowID = subject.GetObjectID();
        Debug(QString("Writing subject [%1] to virtualPath [%2]").arg(subject.ID).arg(subject.VirtualPath()));

        /* iterate through studies */
        QList<squirrelStudy> studies = GetStudyList(subjectRowID);
        for (auto &study : studies) {
            qint64 studyRowID = study.GetObjectID();
            Debug(QString("Writing study [%1] to virtualPath [%2]").arg(study.StudyNumber).arg(study.VirtualPath()));

            /* iterate through series */
            QList<squirrelSeries> serieses = GetSeriesList(studyRowID);
            Debug(QString("Writing [%1] series for [%2][%3]").arg(serieses.size()).arg(subject.ID).arg(study.StudyNumber));
            for (auto series : serieses) {
                QString m;
                QString seriesPath;
                #ifdef Q_OS_WINDOWS
                    seriesPath = QString("%1\\%2").arg(workingDir).arg(series.VirtualPath());
                #else
                    seriesPath = QString("%1/%2").arg(workingDir).arg(series.VirtualPath());
                #endif

                if (fileMode == FileMode::NewPackage) {
                    utils::MakePath(seriesPath,m);
                    Log(QString("Preparing series [%1-%2-%3]...").arg(subject.ID).arg(study.StudyNumber).arg(series.SeriesNumber));
                    Debug(QString("Staging [%1-%2-%3] to tmpdir [%4]. Data format [%5]").arg(subject.ID).arg(study.StudyNumber).arg(series.SeriesNumber).arg(seriesPath).arg(DataFormat));

                    /* orig vs other formats */
                    if (DataFormat == "orig") {
                        Debug(QString("Export data format is 'orig'. Copying [%1] files...").arg(series.stagedFiles.size()), __FUNCTION__);
                        /* copy all of the series files to the temp directory */
                        foreach (QString f, series.stagedFiles) {
                            if (utils::CopyPathToDir(f, seriesPath))
                                Debug(QString("  ... copying original files from %1 to %2").arg(f).arg(seriesPath));
                            else
                                Log(QString("  ERROR copying original files from %1 to %2").arg(f).arg(seriesPath));
                        }
                    }
                    else if ((DataFormat == "anon") || (DataFormat == "anonfull")) {
                        /* anonymize any modality (not just MR) - copy the files directly into the series directory, then anonymize them in place */
                        int numCopyErrors(0);
                        foreach (QString f, series.stagedFiles) {
                            if (utils::CopyFileToDir(f, seriesPath))
                                Debug(QString("  ... copying original files from %1 to %2").arg(f).arg(seriesPath));
                            else {
                                Log(QString("  ERROR copying original files from %1 to %2").arg(f).arg(seriesPath));
                                numCopyErrors++;
                            }
                        }
                        if (numCopyErrors > 0)
                            Log(QString("  ERROR [%1] of [%2] files could not be copied to [%3] for anonymization").arg(numCopyErrors).arg(series.stagedFiles.size()).arg(seriesPath));

                        /* anonymize the directory */
                        squirrelImageIO io;
                        QString m;
                        bool anonOK;
                        if (DataFormat == "anon")
                            anonOK = io.AnonymizeDicomDirInPlace(seriesPath, 1, m);
                        else
                            anonOK = io.AnonymizeDicomDirInPlace(seriesPath, 2, m);
                        if (anonOK)
                            Debug(m, __FUNCTION__);
                        else
                            Log(QString("  ERROR anonymizing DICOM files in [%1]: %2").arg(seriesPath).arg(m));
                    }
                    else if (study.Modality.toUpper() != "MR") {
                        Debug(QString("Study modality is [%1]. Copying files...").arg(study.Modality.toUpper()), __FUNCTION__);
                        /* copy all of the series files to the temp directory */
                        foreach (QString f, series.stagedFiles) {
                            if (utils::CopyPathToDir(f, seriesPath))
                                Debug(QString("  ... copying original files from %1 to %2").arg(f).arg(seriesPath));
                            else
                                Log(QString("  ERROR copying original files from %1 to %2").arg(f).arg(seriesPath));
                        }
                    }
                    else if (DataFormat.contains("nifti")) {
                        int numConv(0), numRename(0);
                        bool gzip;
                        if (DataFormat.contains("gz"))
                            gzip = true;
                        else
                            gzip = false;

                        /* get path of first file to be converted */
                        if (series.stagedFiles.size() > 0) {
                            Log(QString("   ...converting %1 files to Nifti").arg(series.stagedFiles.size()));

                            QFileInfo f(series.stagedFiles[0]);
                            QString origSeriesPath = f.absoluteDir().absolutePath();
                            squirrelImageIO io;
                            QString m3;
                            if (io.ConvertDicom(DataFormat, origSeriesPath, seriesPath, QDir::currentPath(), gzip, utils::CleanString(subject.ID), QString("%1").arg(study.StudyNumber), QString("%1").arg(series.SeriesNumber), "dicom", numConv, numRename, m3))
                                Debug(QString("ConvertDicom() returned [%1]").arg(m3), __FUNCTION__);
                            else
                                Log(QString("ConvertDicom() failed. Returned [%1]").arg(m3));
                        }
                        else {
                            Debug(QString("Variable squirrelSeries.stagedFiles is empty. No files to convert to Nifti"));
                        }
                    }
                    else
                        Log(QString("DataFormat [%1] not recognized").arg(DataFormat));

                    /* get the number of files and size of the series */
                    qint64 c(0), b(0);
                    utils::GetDirSizeAndFileCount(seriesPath, c, b, true); /* recursive: series may hold directory-format recordings */
                    series.FileCount = c;
                    series.Size = b;
                    series.Store();

                    /* write the series .json file, containing the dicom header params */
                    QString paramFilePath = QString("%1/params.json").arg(seriesPath);
                    QByteArray j = QJsonDocument(series.ParamsToJSON()).toJson();
                    if (!utils::WriteTextFile(paramFilePath, j))
                        Log("Error writing [" + paramFilePath + "]");
                }
            }

            /* analysis files. A new package copies series files above, but analysis
               files only go through the staged-file list, so add them here (an
               existing package picks them up via subject.GetStagedFileList() below) */
            if (fileMode == FileMode::NewPackage) {
                QList<squirrelAnalysis> analyses = GetAnalysisList(studyRowID);
                for (auto &analysis : analyses) {
                    analysis.stagedFiles = utils::GetStagedFileList(databaseUUID, analysis.GetObjectID(), Analysis);
                    if (analysis.stagedFiles.isEmpty())
                        continue;

                    /* staged entries may be files or directories */
                    qint64 analysisSize(0), analysisFileCount(0);
                    foreach (QString f, analysis.stagedFiles) {
                        qint64 c(0), b(0);
                        utils::GetPathSizeAndFileCount(f, c, b);
                        analysisFileCount += c;
                        analysisSize += b;
                    }
                    analysis.Size = analysisSize;
                    analysis.FileCount = analysisFileCount;
                    analysis.Store();

                    stagedFiles += analysis.GetStagedFileList();
                    Debug(QString("Staged [%1] analysis files for [%2-%3-%4]").arg(analysis.stagedFiles.size()).arg(subject.ID).arg(study.StudyNumber).arg(analysis.AnalysisName), __FUNCTION__);
                }
            }
        }
    }
    if (!writeDbconn.commit())
        Log(QString("Warning: could not commit write transaction: %1").arg(writeDbconn.lastError().text()));

    /* ----- 2) write .json file ----- */
    Debug("Creating header file...");
    /* create JSON object */
    QJsonObject root;

    QJsonObject pkgInfo;
    pkgInfo["Changes"] = Changes;
    pkgInfo["DataFormat"] = DataFormat;
    /* stamp the write time on the object too, so squirrel.json and the embedded
       squirrel.db (written from these members) carry the same value */
    Datetime = PartialDate::Now().ToString();
    pkgInfo["Datetime"] = Datetime;
    pkgInfo["Description"] = Description;
    pkgInfo["License"] = License;
    pkgInfo["Notes"] = Notes;
    pkgInfo["PackageFormat"] = PackageFormat;
    pkgInfo["PackageName"] = PackageName;
    pkgInfo["Readme"] = Readme;
    pkgInfo["SeriesDirectoryFormat"] = SeriesDirFormat;
    pkgInfo["SquirrelBuild"] = SquirrelBuild;
    pkgInfo["SquirrelVersion"] = SquirrelVersion;
    pkgInfo["StudyDirectoryFormat"] = StudyDirFormat;
    pkgInfo["SubjectDirectoryFormat"] = SubjectDirFormat;

    root["package"] = pkgInfo;

    QJsonObject data;
    QJsonArray JSONsubjects;

    /* add subjects to JSON */
    Log(QString("Adding %1 subjects").arg(subjects.size()));
    for (auto &subject : subjects) {
        JSONsubjects.append(subject.ToJSON());
        /* a new package copies series files in the loop above; an existing
           package has no working directory, so files staged for its series and
           analyses (e.g. by 'modify add') are added to the archive below */
        if (fileMode == ExistingPackage)
            stagedFiles += subject.GetStagedFileList();
    }

    /* add group-analyses */
    QList <squirrelGroupAnalysis> groupAnalyses = GetGroupAnalysisList();
    if (groupAnalyses.size() > 0) {
        Log(QString("Adding %1 group-analyses").arg(groupAnalyses.size()));
        QJsonArray JSONgroupanalyses;
        for (auto &g : groupAnalyses) {
            JSONgroupanalyses.append(g.ToJSON());
            stagedFiles += g.GetStagedFileList();
            Log(QString("Added group-analysis [%1]").arg(g.GroupAnalysisName));
        }
        data["GroupAnalysisCount"] = JSONgroupanalyses.size();
        data["group-analysis"] = JSONgroupanalyses;
    }

    data["SubjectCount"] = JSONsubjects.size();
    data["subjects"] = JSONsubjects;
    root["data"] = data;

    /* add pipelines */
    QString scriptDir;
    QList <squirrelPipeline> pipelines = GetPipelineList();
    if (pipelines.size() > 0) {
        Log(QString("Adding %1 pipelines").arg(pipelines.size()));
        QJsonArray JSONpipelines;
        /* an existing package has no working directory, so the pipeline scripts
           are written to a temp directory and added to the archive below */
        if (fileMode == ExistingPackage)
            MakeTempDir(scriptDir);
        for (auto &p : pipelines) {
            JSONpipelines.append(p.ToJSON(fileMode == ExistingPackage ? scriptDir : workingDir));
            stagedFiles += p.GetStagedFileList();
            if (fileMode == ExistingPackage) {
                stagedFiles.append(QStringPair(QString("%1/pipelines/%2/primaryScript.sh").arg(scriptDir).arg(p.PipelineName), p.VirtualPath()));
                stagedFiles.append(QStringPair(QString("%1/pipelines/%2/secondaryScript.sh").arg(scriptDir).arg(p.PipelineName), p.VirtualPath()));
            }
            Log(QString("Added pipeline [%1]").arg(p.PipelineName));
        }
        root["PipelineCount"] = JSONpipelines.size();
        root["pipelines"] = JSONpipelines;
    }

    /* add experiments */
    QList <squirrelExperiment> exps = GetExperimentList();
    if (exps.size() > 0) {
        Log(QString("Adding %1 experiments").arg(exps.size()));
        QJsonArray JSONexperiments;
        for (auto &e : exps) {
            JSONexperiments.append(e.ToJSON());
            stagedFiles += e.GetStagedFileList();
            Log(QString("Added experiment [%1]").arg(e.ExperimentName));
        }
        root["ExperimentCount"] = JSONexperiments.size();
        root["experiments"] = JSONexperiments;
    }

    /* add data-dictionary */
    QList <squirrelDataDictionary> dicts = GetDataDictionaryList();
    if (dicts.size() > 0) {
        Log(QString("Adding %1 data-dictionaries").arg(dicts.size()));
        QJsonArray JSONdataDictionaries;
        for (auto &d : dicts) {
            JSONdataDictionaries.append(d.ToJSON());
            stagedFiles += d.GetStagedFileList();
            Log("Added data-dictionary");
        }
        root["DataDictionaryCount"] = JSONdataDictionaries.size();
        root["data-dictionaries"] = JSONdataDictionaries;
    }
    root["TotalSize"] = GetUnzipSize();
    root["TotalFileCount"] = GetFileCount();

    QString j = QJsonDocument(root).toJson();

    /* set false if updating an existing package fails, so the caller is told */
    bool archiveOk = true;

    /* write the final .json file */
    if (fileMode == NewPackage) {

        /* copy in all files from the staged files list */
        Debug(QString("stagedFiles size is [%1]").arg(stagedFiles.size()));
        for (int i=0; i<stagedFiles.size(); i++) {
            Debug(QString("[%1] , [%2]").arg(stagedFiles.at(i).first).arg(stagedFiles.at(i).second), __FUNCTION__);
        }

        for (int i=0; i<stagedFiles.size(); i++) {
            QStringPair file = stagedFiles.at(i);

            QString sourcePath = file.first;
            QFileInfo fi(file.first);
            QString fname = fi.fileName();

            QString destPath = workingDir + "/" + file.second + "/" + fname;
            QString destDir = workingDir + "/" + file.second;
            QString m;
            if (!utils::MakePath(destDir,m))
                Log(QString("Error creating directory [%1] - message [%2]").arg(destDir).arg(m));
            else
                Debug(QString("Successfully created directory [%1] - message [%2]").arg(destDir).arg(m), __FUNCTION__);

            Debug(QString("Copying [%1] to [%2]").arg(sourcePath).arg(destPath), __FUNCTION__);
            /* a staged entry may be a directory, which is copied with its structure intact */
            if (fi.isDir()) {
                if (!utils::CopyPathToDir(sourcePath, destDir))
                    Log(QString("Error copying directory [%1] to [%2]").arg(sourcePath).arg(destDir));
            }
            else if (!QFile::copy(sourcePath, destPath))
                Log(QString("Error copying [%1] to [%2]").arg(sourcePath).arg(destPath));
        }

        /* now that every file is in the working directory, the package totals are what
         * is actually there (series data and params.json, analysis/experiment/pipeline
         * files, generated pipeline scripts), rather than the sum of per-object counts */
        qint64 totalFiles(0), totalBytes(0);
        utils::GetPathSizeAndFileCount(workingDir, totalFiles, totalBytes);
        root["TotalFileCount"] = totalFiles;
        root["TotalSize"] = totalBytes;
        j = QJsonDocument(root).toJson();

        //Log("Zipping the archive from a temp directory");

        /* write the .json file to the temp dir */
        QString jsonFilePath = workingDir + "/squirrel.json";
        if (!utils::WriteTextFile(jsonFilePath, j))
            Log("Error writing [" + jsonFilePath + "]");

        QString m;
        Log("Writing package...");
        if (CompressDirectoryToArchive(workingDir, GetPackagePath(), m)) {
            QFileInfo fi(GetPackagePath());
            qint64 zipSize = fi.size();
            Log(QString("Finished writing package [%1]. Size is [%2] bytes").arg(GetPackagePath()).arg(zipSize));

            /* delete the squirrel temp dir */
            DeleteTempDir(workingDir);
        }
        else {
            Log("Error creating zip file [" + GetPackagePath() + "]  message [" + m + "]");
            return false;
        }
    }
    else {

        /* update all files from the staged files list. Each pair is (disk path,
           virtual directory in the package), so the archive path is that
           directory plus the file's own name */
        QStringList diskPaths, archivePaths;
        for (int i=0; i<stagedFiles.size(); i++) {
            QStringPair file = stagedFiles.at(i);
            /* a staged directory expands to each of its files, keeping relative paths */
            for (auto &p : utils::ExpandStagedPath(file.first, file.second)) {
                diskPaths.append(p.first);
                archivePaths.append(p.second);
            }
        }
        Log("Adding/updating files in existing package");
        QString m;
        if (!diskPaths.isEmpty() && !AddFilesToArchive(diskPaths, archivePaths, GetPackagePath(), m)) {
            Log("Error [" + m + "] adding file(s) to archive");
            archiveOk = false;
        }
        if (!scriptDir.isEmpty())
            DeleteTempDir(scriptDir);

        /* update the package in place with the new .json file */
        Log("Updating existing package");
        if (!UpdateMemoryFileToArchive(j, "squirrel.json", GetPackagePath(), m)) {
            Log("Error [" + m + "] compressing memory file to archive");
            archiveOk = false;
        }
    }

    /* keep the embedded "squirrel.db" read-cache in sync with what was just
       written to squirrel.json above - see WriteEmbeddedDatabase(). This is a
       performance cache, not the package's record of truth, so a failure here
       is logged but does not fail the write. Skipped if the update above
       failed: the database would describe changes the package doesn't have,
       and an out-of-date squirrel.db is ignored by Read() anyway. */
    if (archiveOk) {
        QString embedMsg;
        if (!WriteEmbeddedDatabase(embedMsg))
            Log("Warning: unable to write embedded database [squirrel.db]. Message [" + embedMsg + "]");
    }

    /* write the log file */
    if (writeLog)
        utils::WriteTextFile(logfile, log);

    return archiveOk;
}


/* ------------------------------------------------------------ */
/* ----- WriteUpdate ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Update the squirrel package *header only*, in place. All parameters should be set first
 * @return true if successfuly written, false otherwise
 */
bool squirrel::WriteUpdate() {
    QString m;

    /* create the log file */
    QFileInfo finfo(GetPackagePath());
    logfile = QString(finfo.absolutePath() + "/squirrel-" + utils::CreateLogDate() + ".log");

    /* create JSON object */
    QJsonObject root;

    QJsonObject pkgInfo;
    pkgInfo["Changes"] = Changes;
    pkgInfo["DataFormat"] = DataFormat;
    /* stamp the write time on the object too, so squirrel.json and the embedded
       squirrel.db (written from these members) carry the same value */
    Datetime = PartialDate::Now().ToString();
    pkgInfo["Datetime"] = Datetime;
    pkgInfo["Description"] = Description;
    pkgInfo["License"] = License;
    pkgInfo["Notes"] = Notes;
    pkgInfo["PackageFormat"] = PackageFormat;
    pkgInfo["PackageName"] = PackageName;
    pkgInfo["Readme"] = Readme;
    pkgInfo["SeriesDirectoryFormat"] = SeriesDirFormat;
    pkgInfo["SquirrelBuild"] = SquirrelBuild;
    pkgInfo["SquirrelVersion"] = SquirrelVersion;
    pkgInfo["StudyDirectoryFormat"] = StudyDirFormat;
    pkgInfo["SubjectDirectoryFormat"] = SubjectDirFormat;

    root["package"] = pkgInfo;

    QJsonObject data;
    QJsonArray JSONsubjects;

    /* add subjects to JSON */
    QList<squirrelSubject> subjectses = GetSubjectList();
    Log(QString("Adding %1 subjects").arg(subjectses.size()));
    for (auto &subject : subjectses) {
        JSONsubjects.append(subject.ToJSON());
        Log("Added subject [" + subject.ID + "]");
    }

    /* add group-analyses */
    QList <squirrelGroupAnalysis> groupAnalyses = GetGroupAnalysisList();
    if (groupAnalyses.size() > 0) {
        Log(QString("Adding %1 group-analyses").arg(groupAnalyses.size()));
        QJsonArray JSONgroupanalyses;
        for (auto &g : groupAnalyses) {
            JSONgroupanalyses.append(g.ToJSON());
            Log(QString("Added group-analysis [%1]").arg(g.GroupAnalysisName));
        }
        data["GroupAnalysisCount"] = JSONgroupanalyses.size();
        data["group-analysis"] = JSONgroupanalyses;
    }

    data["SubjectCount"] = JSONsubjects.size();
    data["subjects"] = JSONsubjects;
    root["data"] = data;

    /* add pipelines */
    QString scriptDir;
    QStringList scriptDiskPaths, scriptArchivePaths;
    QList <squirrelPipeline> pipelines = GetPipelineList();
    if (pipelines.size() > 0) {
        Log(QString("Adding %1 pipelines").arg(pipelines.size()));
        QJsonArray JSONpipelines;
        /* WriteUpdate() only works on an existing package, which has no working
           directory, so the pipeline scripts are written to a temp directory and
           added to the archive below */
        MakeTempDir(scriptDir);
        for (auto &p : pipelines) {
            JSONpipelines.append(p.ToJSON(scriptDir));
            scriptDiskPaths << QString("%1/pipelines/%2/primaryScript.sh").arg(scriptDir).arg(p.PipelineName)
                            << QString("%1/pipelines/%2/secondaryScript.sh").arg(scriptDir).arg(p.PipelineName);
            scriptArchivePaths << QString("%1/primaryScript.sh").arg(p.VirtualPath())
                               << QString("%1/secondaryScript.sh").arg(p.VirtualPath());
            Log(QString("Added pipeline [%1]").arg(p.PipelineName));
        }
        root["PipelineCount"] = JSONpipelines.size();
        root["pipelines"] = JSONpipelines;
    }

    /* add experiments */
    QList <squirrelExperiment> exps = GetExperimentList();
    if (exps.size() > 0) {
        Log(QString("Adding %1 experiments").arg(exps.size()));
        QJsonArray JSONexperiments;
        for (auto &e : exps) {
            JSONexperiments.append(e.ToJSON());
            Log(QString("Added experiment [%1]").arg(e.ExperimentName));
        }
        root["ExperimentCount"] = JSONexperiments.size();
        root["experiments"] = JSONexperiments;
    }

    /* add data-dictionary */
    QList <squirrelDataDictionary> dicts = GetDataDictionaryList();
    if (dicts.size() > 0) {
        Log(QString("Adding %1 data-dictionaries").arg(dicts.size()));
        QJsonArray JSONdataDictionaries;
        for (auto &d : dicts) {
            JSONdataDictionaries.append(d.ToJSON());
            Log("Added data-dictionary");
        }
        root["DataDictionaryCount"] = JSONdataDictionaries.size();
        root["data-dictionaries"] = JSONdataDictionaries;
    }
    root["TotalSize"] = GetUnzipSize();
    root["TotalFileCount"] = GetFileCount();

    QString j = QJsonDocument(root).toJson();

    /* update the package in place with the new .json file */
    bool archiveOk = true;
    Log("Updating existing package");
    if (!UpdateMemoryFileToArchive(j, "squirrel.json", GetPackagePath(), m)) {
        Log("Error [" + m + "] compressing memory file to archive");
        archiveOk = false;
    }

    /* add the pipeline scripts */
    if (!scriptDiskPaths.isEmpty() && !AddFilesToArchive(scriptDiskPaths, scriptArchivePaths, GetPackagePath(), m)) {
        Log("Error [" + m + "] adding pipeline script(s) to archive");
        archiveOk = false;
    }
    if (!scriptDir.isEmpty())
        DeleteTempDir(scriptDir);

    /* keep the embedded "squirrel.db" read-cache in sync - see Write() and
       WriteEmbeddedDatabase(). Logged but non-fatal on failure, and skipped if
       the update above failed (see Write()). */
    if (archiveOk) {
        QString embedMsg;
        if (!WriteEmbeddedDatabase(embedMsg))
            Log("Warning: unable to write embedded database [squirrel.db]. Message [" + embedMsg + "]");
    }

    /* write the log file */
    if (writeLog)
        utils::WriteTextFile(logfile, log);

    return archiveOk;
}


/* ------------------------------------------------------------ */
/* ----- WriteEmbeddedDatabase ----------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Serialize the current in-memory database and embed it in the package
 * as "squirrel.db", so a later Read() can load it directly instead of
 * re-parsing squirrel.json and re-inserting every row.
 *
 * Called automatically by Write() and WriteUpdate() right after they write
 * squirrel.json. squirrel.json remains the package's record of truth;
 * squirrel.db is a derived read cache, and ReadEmbeddedDatabase() only uses it
 * when it is still consistent with squirrel.json. To make that checkable, the
 * embedded Package row carries:
 *   JsonHash - SHA-256 of the squirrel.json in the archive right now
 *   FullRead - 1 if this object's data came from a full (non-quick) read
 *
 * The live database is serialized to a temp file and all changes are made to
 * that copy only, so the caller's database is left exactly as it was. The copy
 * is scrubbed of data that must not be distributed in the package: StagedFiles
 * (absolute source paths on the writing machine) and the PHI series params
 * that params.json also omits (see squirrelSeries::AnonymizedParamKeys()).
 *
 * @param m output message describing success or failure
 * @return true if successful
 */
bool squirrel::WriteEmbeddedDatabase(QString &m) {
    QSqlDatabase dbconn = QSqlDatabase::database(databaseUUID);

    const QString jsonHash = GetArchiveJsonHash();
    if (jsonHash.isEmpty()) {
        m = "Unable to read squirrel.json from package to compute its hash";
        return false;
    }

    /* serialize the live database to a plain file. VACUUM INTO doesn't support
       bind parameters in the Qt sqlite driver, so the path is inlined - it's
       always our own temp path, never external input. */
    QString tempDbPath = QDir::tempPath() + "/" + databaseUUID + "-embed.db";
    QFile::remove(tempDbPath);

    QSqlQuery qv(dbconn);
    qv.prepare(QString("VACUUM INTO '%1'").arg(QString(tempDbPath).replace("'", "''")));
    if (!utils::SQLQuery(qv, __FUNCTION__, __FILE__, __LINE__)) {
        m = "Unable to serialize database to file [" + tempDbPath + "]. Error [" + dbconn.lastError().text() + "]";
        QFile::remove(tempDbPath);
        return false;
    }

    /* scrub and stamp the copy through its own connection */
    const QString embedConnName = databaseUUID + "-embed";
    bool prepOk = true;
    {
        QSqlDatabase edb = QSqlDatabase::addDatabase("QSQLITE", embedConnName);
        edb.setDatabaseName(tempDbPath);
        if (!edb.open()) {
            m = "Unable to open serialized database [" + tempDbPath + "]. Error [" + edb.lastError().text() + "]";
            prepOk = false;
        }
        else {
            auto exec = [&](QSqlQuery &q, const QString &what) {
                if (prepOk && !utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__)) {
                    m = "Unable to " + what + " in embedded database. Error [" + q.lastError().text() + "]";
                    prepOk = false;
                }
                q.finish(); /* VACUUM fails while any statement is still active */
            };

            /* zero deleted content, so scrubbed values don't survive in free pages */
            QSqlQuery qs(edb);
            qs.prepare("PRAGMA secure_delete=ON");
            exec(qs, "enable secure_delete");

            QSqlQuery qsf(edb);
            qsf.prepare("delete from StagedFiles");
            exec(qsf, "clear StagedFiles");

            const QStringList phiKeys = squirrelSeries::AnonymizedParamKeys();
            QStringList placeholders;
            for (int i = 0; i < phiKeys.size(); i++)
                placeholders << "?";
            QSqlQuery qparams(edb);
            qparams.prepare("delete from Params where ParamKey in (" + placeholders.join(",") + ")");
            for (int i = 0; i < phiKeys.size(); i++)
                qparams.bindValue(i, phiKeys.at(i));
            exec(qparams, "remove PHI params");

            /* the Package table is never populated from squirrel.json (package
               fields live only as members on this object), so write it here.
               Cleared first: a database loaded from a previous squirrel.db
               already carries a Package row. */
            QSqlQuery qclear(edb);
            qclear.prepare("delete from Package");
            exec(qclear, "clear Package");

            QSqlQuery qp(edb);
            qp.prepare("insert into Package (Name, Description, Datetime, SubjectDirFormat, StudyDirFormat, SeriesDirFormat, PackageDataFormat, License, Readme, Changes, Notes, PackageFormat, SquirrelBuild, SquirrelVersion, JsonHash, FullRead) "
                       "values (:Name, :Description, :Datetime, :SubjectDirFormat, :StudyDirFormat, :SeriesDirFormat, :PackageDataFormat, :License, :Readme, :Changes, :Notes, :PackageFormat, :SquirrelBuild, :SquirrelVersion, :JsonHash, :FullRead)");
            qp.bindValue(":Name", PackageName);
            qp.bindValue(":Description", Description);
            qp.bindValue(":Datetime", Datetime);
            qp.bindValue(":SubjectDirFormat", SubjectDirFormat);
            qp.bindValue(":StudyDirFormat", StudyDirFormat);
            qp.bindValue(":SeriesDirFormat", SeriesDirFormat);
            qp.bindValue(":PackageDataFormat", DataFormat);
            qp.bindValue(":License", License);
            qp.bindValue(":Readme", Readme);
            qp.bindValue(":Changes", Changes);
            qp.bindValue(":Notes", Notes);
            qp.bindValue(":PackageFormat", PackageFormat);
            qp.bindValue(":SquirrelBuild", SquirrelBuild);
            qp.bindValue(":SquirrelVersion", SquirrelVersion);
            qp.bindValue(":JsonHash", jsonHash);
            qp.bindValue(":FullRead", dbFromFullRead ? 1 : 0);
            exec(qp, "write Package row");

            /* rebuild the file so no freed pages are left behind */
            QSqlQuery qvac(edb);
            qvac.prepare("VACUUM");
            exec(qvac, "compact");

            edb.close();
        }
    }
    QSqlDatabase::removeDatabase(embedConnName);

    if (!prepOk) {
        QFile::remove(tempDbPath);
        return false;
    }

    bool ok = AddFilesToArchive(QStringList() << tempDbPath, QStringList() << "squirrel.db", GetPackagePath(), m);
    QFile::remove(tempDbPath);
    return ok;
}


/* ------------------------------------------------------------ */
/* ----- GetArchiveJsonHash ----------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Fingerprint of the squirrel.json currently stored in the package,
 * used to tie an embedded squirrel.db to the exact JSON it was built alongside.
 *
 * Normally "crc32:<hex>:size:<bytes>", read from the archive's own index (7z
 * and zip store a CRC32 for every entry), so no data is extracted - checking
 * freshness costs about the same as listing the archive, regardless of how
 * large squirrel.json is. The CRC guards against accidental changes (a
 * rewritten header, an older squirrel build), which is all this cache needs.
 * If the archive has no CRC for the entry, or legacySha256 is set (for
 * squirrel.db files stamped before this existed), squirrel.json is extracted
 * and "sha256:<hex>" / the bare SHA-256 hex digest is returned instead.
 *
 * @param legacySha256 true to return the bare SHA-256 hex digest
 * @return the fingerprint, or an empty string if squirrel.json is unreadable
 */
QString squirrel::GetArchiveJsonHash(bool legacySha256) {
    if (!legacySha256) {
        try {
            using namespace bit7z;
            Bit7zLibrary lib(p7zipLibPath.toStdString());
            const bit7z::BitInOutFormat &fmt = GetPackagePath().endsWith(".zip", Qt::CaseInsensitive) ? BitFormat::Zip : BitFormat::SevenZip;
            BitArchiveReader reader(lib, GetPackagePath().toStdString(), fmt);
            for (const auto &item : reader.items()) {
                if (ArchiveItemPath(item.path()) != "squirrel.json")
                    continue;
                if (item.itemProperty(BitProperty::CRC).isEmpty())
                    break; /* no CRC recorded - fall back to hashing the contents */
                return QString("crc32:%1:size:%2").arg(item.crc(), 8, 16, QChar('0')).arg(item.size());
            }
        }
        catch (const std::exception &ex) {
            Debug("Unable to read archive index for squirrel.json fingerprint [" + QString(ex.what()) + "]", __FUNCTION__);
        }
    }

    QByteArray jsonBytes;
    if (!ExtractArchiveFileToMemory(GetPackagePath(), "squirrel.json", jsonBytes))
        return QString();
    const QString sha = QString::fromLatin1(QCryptographicHash::hash(jsonBytes, QCryptographicHash::Sha256).toHex());
    return legacySha256 ? sha : "sha256:" + sha;
}


/* ------------------------------------------------------------ */
/* ----- Extract ---------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Extract the entire package archive to a directory on disk
 * @param destinationDir directory to extract the package into
 * @param m output message describing success or failure
 * @return true if successful
 */
bool squirrel::Extract(QString destinationDir, QString &m) {
    m = "Extracting [" + packagePath + "] to [" + destinationDir + "]";
    if (ExtractArchiveToDirectory(packagePath, destinationDir, m))
        return true;
    else
        return false;
}


/* ------------------------------------------------------------ */
/* ----- Validate --------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Validate if a squirrel package is readable
 * @return true if valid squirrel file, false otherwise
 */
bool squirrel::Validate() {

    if (Read())
        return true;
    else
        return false;
}


/* ------------------------------------------------------------ */
/* ----- GetLogBuffer ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Return and clear the accumulated log buffer since the last call
 * @return log messages accumulated since the last call to GetLogBuffer()
 */
QString squirrel::GetLogBuffer() {

    QMutexLocker locker(&logMutex);
    QString ret = logBuffer;
    logBuffer = "";

    return ret;
}


/* ------------------------------------------------------------ */
/* ----- GetLog ----------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Return the entire log accumulated so far
 * @return the full log
 *
 * Thread-safe: may be called from a different thread than the one running a
 * long operation.
 */
QString squirrel::GetLog() {
    QMutexLocker locker(&logMutex);
    return log;
}


/* ------------------------------------------------------------ */
/* ----- GetProgress ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Return the progress (0-100) of the current long operation
 * @return progress percentage, 0.0 to 100.0
 *
 * Currently driven by the archive compression phase of Write(). Thread-safe:
 * intended to be polled from a different thread while Write() runs.
 */
double squirrel::GetProgress() {
    QMutexLocker locker(&logMutex);
    return progress;
}


/* ------------------------------------------------------------ */
/* ----- ResetProgress ---------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Reset progress to 0 at the start of a long operation
 */
void squirrel::ResetProgress() {
    QMutexLocker locker(&logMutex);
    progress = 0.0;
    lastLoggedProgressPct = -1;
}


/* ------------------------------------------------------------ */
/* ----- SetProgress ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Update the progress of the current long operation
 * @param pct progress percentage, clamped to 0.0 - 100.0
 *
 * Updates the pollable progress value and, whenever the whole-number percent
 * changes, appends a throttled "Compressing..." line to the log buffer so a
 * polling parent sees textual progress too. Called from the bit7z compression
 * callback, which may fire thousands of times; the whole-percent throttle keeps
 * the log from being flooded. Thread-safe.
 */
void squirrel::SetProgress(double pct) {
    if (pct < 0.0) pct = 0.0;
    if (pct > 100.0) pct = 100.0;

    QString line;
    {
        QMutexLocker locker(&logMutex);
        progress = pct;
        int p = (int)pct;
        if (p != lastLoggedProgressPct) {
            lastLoggedProgressPct = p;
            line = QString("Compressing package... %1%\n").arg(p);
            log.append(line);
            logBuffer.append(line);
        }
    }

    /* redraw the console progress bar (CLI use) only when the percent changed */
    if (!line.isEmpty() && !quiet)
        utils::PrintProgress(pct / 100.0);
}


/* ------------------------------------------------------------ */
/* ----- PrintTree -------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print the details of a package, including all objects
 */
QString squirrel::PrintTree() {
    QString str;

    /* print package info */
    str += PrintPackage();

    /* iterate through subjects */
    QList<squirrelSubject> subjects = GetSubjectList();
    foreach (squirrelSubject sub, subjects) {
        //qint64 subjectRowID = sub.GetObjectID();
        str += sub.PrintTree(false);

        /* get intervention/observation list */
        QList<squirrelObservation> observations = GetObservationList(sub.GetObjectID());
        QList<squirrelIntervention> interventions = GetInterventionList(sub.GetObjectID());
        str += utils::Print(QString("        %1 interventions   %2 observations").arg(interventions.size()).arg(observations.size()));
    }

    /* iterate through pipelines */
    str += PrintPipelines();

    /* iterate through experiments */
    str += PrintExperiments();

    return str;
}


/* ------------------------------------------------------------ */
/* ----- Print ------------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Print the details of a package, including all objects
 */
QString squirrel::Print(bool detail) {
    QString str;

    /* print package info */
    str += PrintPackage();

    /* iterate through subjects */
    QList<squirrelSubject> subjects = GetSubjectList();
    foreach (squirrelSubject sub, subjects) {
        qint64 subjectRowID = sub.GetObjectID();
        str += sub.PrintDetails();

        /* iterate through studies */
        QList<squirrelStudy> studies = GetStudyList(subjectRowID);
        foreach (squirrelStudy study, studies) {
            qint64 studyRowID = study.GetObjectID();
            str += study.PrintStudy(List);

            /* iterate through series */
            QList<squirrelSeries> serieses = GetSeriesList(studyRowID);
            foreach (squirrelSeries series, serieses) {
                str += series.PrintSeries(Details);
            }

            /* iterate through analyses */
            QList<squirrelAnalysis> analyses = GetAnalysisList(studyRowID);
            foreach (squirrelAnalysis analysis, analyses) {
                str += analysis.PrintAnalysis();
            }
        }

        /* iterate through observations */
        QList<squirrelObservation> observations = GetObservationList(subjectRowID);
        if (detail)
            foreach (squirrelObservation observation, observations)
                str += observation.PrintObservation();
        else
            str += QString("[%1 observations]").arg(observations.size());

        /* iterate through Interventions */
        QList<squirrelIntervention> interventions = GetInterventionList(subjectRowID);
        if (detail)
            foreach (squirrelIntervention intervention, interventions)
                str += intervention.PrintIntervention();
        else
            str += QString("[%1 interventions]").arg(interventions.size());

    }

    /* iterate through pipelines */
    str += PrintPipelines();

    /* iterate through experiments */
    str += PrintExperiments();

    return str;
}


/* ------------------------------------------------------------ */
/* ----- GetUnzipSize ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get the unzipped size of the squirrel package in bytes
 * @return unzipped size of the squirrel package in bytes
 */
qint64 squirrel::GetUnzipSize() {

    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare(
        "select "
        "(select coalesce(sum(Size),0) from Analysis) +"
        "(select coalesce(sum(Size),0) from DataDictionary) +"
        "(select coalesce(sum(Size),0) from Experiment) +"
        "(select coalesce(sum(Size),0) from GroupAnalysis) +"
        "(select coalesce(sum(Size),0) + coalesce(sum(BehavioralSize),0) from Series) as TotalSize"
    );
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    q.first();
    return q.value("TotalSize").toLongLong();
}


/* ------------------------------------------------------------ */
/* ----- GetFileCount ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Get the number of files in the squirrel package
 * @return total number of files in the package
 */
qint64 squirrel::GetFileCount() {

    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare(
        "select "
        "(select coalesce(sum(FileCount),0) from Analysis) +"
        "(select coalesce(sum(FileCount),0) from DataDictionary) +"
        "(select coalesce(sum(FileCount),0) from Experiment) +"
        "(select coalesce(sum(FileCount),0) from GroupAnalysis) +"
        "(select coalesce(sum(FileCount),0) + coalesce(sum(BehavioralFileCount),0) from Series) as TotalFileCount"
    );
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    q.first();
    return q.value("TotalFileCount").toLongLong();
}


/* ------------------------------------------------------------ */
/* ----- GetObjectCount --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get the count for a specified object
 * @param object the object to get a count of
 * @return the number of objects
 */
qint64 squirrel::GetObjectCount(ObjectType object) {
    qint64 count(0);
    QString table;

    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    switch (object) {
        case Analysis: table = "Analysis"; break;
        case DataDictionary: table = "DataDictionary"; break;
        case DataDictionaryItem: table = "DataDictionaryItem"; break;
        case Experiment: table = "Experiment"; break;
        case GroupAnalysis: table = "GroupAnalysis"; break;
        case Intervention: table = "Intervention"; break;
        case Observation: table = "Observation"; break;
        case Pipeline: table = "Pipeline"; break;
        case Series: table = "Series"; break;
        case Study: table = "Study"; break;
        case Subject: table = "Subject"; break;
        default: return -1;
    }

    q.prepare("select count(*) 'count' from " + table);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.first())
        count = q.value("count").toInt();

    return count;
}


/* ------------------------------------------------------------ */
/* ----- PrintPackage ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print package details
 */
QString squirrel::PrintPackage() {
    QString str;

    qint64 numAnalyses = GetObjectCount(Analysis);
    qint64 numDataDictionaries = GetObjectCount(DataDictionary);
    //qint64 numDataDictionaryItem = GetObjectCount(DataDictionaryItem);
    qint64 numExperiments = GetObjectCount(Experiment);
    qint64 numGroupAnalyses = GetObjectCount(GroupAnalysis);
    qint64 numInterventions = GetObjectCount(Intervention);
    qint64 numObservations = GetObjectCount(Observation);
    qint64 numPipelines = GetObjectCount(Pipeline);
    qint64 numSeries = GetObjectCount(Series);
    qint64 numStudies = GetObjectCount(Study);
    qint64 numSubjects = GetObjectCount(Subject);

    QString fileModeStr = "UnknownFileMode";
    if (fileMode == FileMode::NewPackage) fileModeStr = "NewPackage";
    if (fileMode == FileMode::ExistingPackage) fileModeStr = "ExistingPackage";

    str += utils::Print("Squirrel Package: " + GetPackagePath());
    str += utils::Print(QString("  DataFormat: %1").arg(DataFormat));
    str += utils::Print(QString("  Date: %1").arg(Datetime));
    str += utils::Print(QString("  Description: %1").arg(Description));
    str += utils::Print(QString("  DirectoryFormat (subject, study, series): %1, %2, %3").arg(SubjectDirFormat).arg(StudyDirFormat).arg(SeriesDirFormat));
    str += utils::Print(QString("  FileMode: %1").arg(fileModeStr));
    str += utils::Print(QString("  Files:\n    %1 files\n    %2 (unzipped)").arg(GetFileCount()).arg(utils::HumanReadableSize(GetUnzipSize())));
    //str += utils::Print(QString("  Files:\n    %1 files\n    %2 bytes (unzipped)").arg(GetFileCount()).arg(GetUnzipSize()));
    str += utils::Print(QString("  PackageName: %1").arg(PackageName));
    str += utils::Print(QString("  SquirrelBuild: %1").arg(SquirrelBuild));
    str += utils::Print(QString("  SquirrelVersion: %1").arg(SquirrelVersion));
    str += utils::Print(QString("  Objects:\n    +-- %1 subjects\n    |  +-- %4 observations\n    |  +-- %5 Interventions\n    |  +-- %2 studies\n    |  +---- %3 series\n    |  +---- %6 analyses\n    +-- %7 experiments\n    +-- %8 pipelines\n    +-- %9 group analyses\n    +-- %10 data dictionary").arg(numSubjects).arg(numStudies).arg(numSeries).arg(numObservations).arg(numInterventions).arg(numAnalyses).arg(numExperiments).arg(numPipelines).arg(numGroupAnalyses).arg(numDataDictionaries));

    qint64 peakMem = utils::GetPeakMemoryBytes();
    str += utils::Print(QString("  PeakMemory: %1").arg(peakMem > 0 ? utils::HumanReadableSize(peakMem) : QString("N/A")));

    return str;
}


/* ------------------------------------------------------------ */
/* ----- MakeTempDir ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Make a temporary directory
 * @return true if created/exists, false otherwise
 */
bool squirrel::MakeTempDir(QString &dir) {

    QString d;
    if (cmdLineExec)
        d = QString(QDir::tempPath() + "/%1").arg(utils::GenerateRandomString(20));
    else
        d = QString(GetSystemTempDir() + "/%1").arg(utils::GenerateRandomString(20));

    QString m;
    if (utils::MakePath(d, m)) {
        dir = d;
        return true;
    }
    else {
        dir = "";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- DeleteTempDir ---------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Delete a temporary directory
 * @return true if created/exists, false otherwise
 */
bool squirrel::DeleteTempDir(QString dir) {
    /* delete the tmp dir, if it exists */
    if (utils::FileExists(dir)) {
        Debug("Temporary directory [" + dir + "] exists and will be deleted", __FUNCTION__);
        QString m;
        if (!utils::RemoveDir(dir, m)) {
            Log("Error [" + m + "] removing directory [" + dir + "]");
            return false;
        }
    }
    return true;
}


/* ------------------------------------------------------------ */
/* ----- AddStagedFiles --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Add the paths of staged files to a specified object
 * These files will be copied when the package is written
 * @param object The object type to add
 * @param rowid the database row ID of the object
 * @param files the list of files to be staged
 * @return
 */
bool squirrel::AddStagedFiles(ObjectType object, qint64 rowid, QStringList files) {

    if (rowid < 0) return false;
    if (files.size() <= 0) return false;

    utils::Print(QString("Adding [%1] files of type [%2] to rowID [%3]").arg(files.size()).arg(ObjectTypeToString(object)).arg(rowid));

    if (object == Series) {
        squirrelSeries s(databaseUUID);
        s.SetObjectID(rowid);
        if (s.Get()) {
            foreach (QString f, files) {
                s.stagedFiles.append(f);
                Debug(QString("Appended file [%1] of type [%2] to rowID [%3]. Size is now [%4]").arg(f).arg(ObjectTypeToString(object)).arg(rowid).arg(s.stagedFiles.size()), __FUNCTION__);
            }
            if (s.Store())
                return true;
        }
        else {
            Debug("Unable to get series object. Error [" + s.Error() + "]", __FUNCTION__);
        }
    }

    if (object == Experiment) {
        squirrelExperiment e(databaseUUID);
        e.SetObjectID(rowid);
        if (e.Get()) {
            foreach (QString f, files)
                e.stagedFiles.append(f);
            if (e.Store())
                return true;
        }
    }

    if (object == Pipeline) {
        squirrelPipeline p(databaseUUID);
        p.SetObjectID(rowid);
        if (p.Get()) {
            foreach (QString f, files)
                p.stagedFiles.append(f);
            if (p.Store())
                return true;
        }
    }

    if (object == Analysis) {
        squirrelAnalysis a(databaseUUID);
        a.SetObjectID(rowid);
        if (a.Get()) {
            foreach (QString f, files)
                a.stagedFiles.append(f);
            if (a.Store())
                return true;
        }
    }

    if (object == GroupAnalysis) {
        squirrelGroupAnalysis g(databaseUUID);
        g.SetObjectID(rowid);
        if (g.Get()) {
            foreach (QString f, files)
                g.stagedFiles.append(f);
            if (g.Store())
                return true;
        }
    }

    return false;
}


/* ------------------------------------------------------------ */
/* ----- GetTempDir ------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get the automatically created temp directory
 * @return the temp directory
 */
QString squirrel::GetTempDir() {
    return workingDir;
}


/* ------------------------------------------------------------ */
/* ----- Log -------------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Record a log to a string and print to the screen
 * @param s The log message
 * @param func The function that called this function
 */
void squirrel::Log(QString s) {
    if (s.trimmed() != "") {
        {
            QMutexLocker locker(&logMutex);
            log.append(QString("%1\n").arg(s));
            logBuffer.append(QString("%1\n").arg(s));
        }
        if (!quiet) {
            utils::Print(s);
        }
    }
}


/* ------------------------------------------------------------ */
/* ----- Debug ------------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Append a debug message to the log (only when debug mode is enabled)
 * @param s the message to log
 * @param func the calling function name, typically passed via __FUNCTION__
 */
void squirrel::Debug(QString s, QString func) {
    if (debug) {
        if (s.trimmed() != "") {
            {
                QMutexLocker locker(&logMutex);
                log.append(QString("Debug %1() %2\n").arg(func).arg(s));
                logBuffer.append(QString("Debug %1() %2\n").arg(func).arg(s));
            }
            utils::Print(QString("Debug %1() %2").arg(func).arg(s));
        }
    }
}


/* ------------------------------------------------------------ */
/* ----- ReadParamsFile --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Reads a JSON key/value pair file into a hash
 * @param f JSON file
 * @return list of key/value pairs
 */
QHash<QString, QString> squirrel::ReadParamsFile(QString f) {

    /* get the JSON document and root object */
    QJsonDocument d = QJsonDocument::fromJson(f.toUtf8());

    QHash<QString, QString> tags;

    QJsonObject json = d.object();
    foreach(const QString& key, json.keys()) {
        tags[key] = json.value(key).toString();
    }
    return tags;

}


/* ------------------------------------------------------------ */
/* ----- PrintSubjects ---------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print a list of subjects to stdout
 * @param details true to print details, false to print list of subject IDs
 */
QString squirrel::PrintSubjects(DatasetType dataType, PrintFormat printFormat) {
    QString str;

    QList <squirrelSubject> subjects = GetSubjectList();
    int count = subjects.size();
    if (count > 0) {

        /* get the data */
        QList <QStringHash> rows;
        QStringList keys;
        foreach (squirrelSubject s, subjects) {
            if (s.Get()) {
                QStringHash row = s.GetData(dataType);
                rows.append(row);

                /* get the keys */
                keys.append(row.keys());
            }
        }
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"Subject.ID"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str += utils::Print("No subjects in this package");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintStudies ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print a list of studies to the stdout
 * @param subjectID the subject ID to print studies for
 * @param details true to print details, false to print list of study numbers
 */
QString squirrel::PrintStudies(DatasetType dataType, PrintFormat printFormat, qint64 subjectRowID) {
    QString str;

    QList <squirrelStudy> studies = GetStudyList(subjectRowID);
    int count = studies.size();
    if (count > 0) {

        /* get the data */
        QList <QStringHash> rows;
        QStringList keys;
        foreach (squirrelStudy s, studies) {
            if (s.Get()) {
                QStringHash row = s.GetData(dataType);

                /* add in subject information */
                squirrelSubject subj = GetSubject(s.subjectRowID);
                subj.Get();
                QStringHash row2 = subj.GetData(dataType == DatasetID ? DatasetID : DatasetBasic);
                row = utils::MergeStringHash(row, row2);

                rows.append(row);

                /* get the keys */
                keys.append(row.keys());
            }
        }
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"Subject.ID", "Study.Number"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str = utils::Print("No studies found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintSeries ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Print a list of series to stdout
 * @param subjectID the subject ID
 * @param studyNum the study number
 * @param details true to print details, false to print list of series numbers
 */
QString squirrel::PrintSeries(DatasetType dataType, PrintFormat printFormat, qint64 studyRowID, qint64 subjectRowID) {
    QString str;

    /* all series in one study, all series for one subject, or all series in the package */
    QList <squirrelSeries> series;
    if ((studyRowID < 0) && (subjectRowID >= 0)) {
        foreach (squirrelStudy study, GetStudyList(subjectRowID))
            series.append(GetSeriesList(study.GetObjectID()));
    }
    else
        series = GetSeriesList(studyRowID);
    int count = series.size();
    if (count > 0) {

        /* get the data */
        QList <QStringHash> rows;
        QStringList keys;
        foreach (squirrelSeries s, series) {
            if (s.Get()) {
                QStringHash row = s.GetData(dataType);

                /* add in subject information */
                squirrelStudy stud = GetStudy(s.studyRowID);
                stud.Get();
                QStringHash row2 = stud.GetData(dataType == DatasetID ? DatasetID : DatasetBasic);
                row = utils::MergeStringHash(row, row2);

                /* add in subject information */
                squirrelSubject subj = GetSubject(s.subjectRowID);
                subj.Get();
                QStringHash row3 = subj.GetData(dataType == DatasetID ? DatasetID : DatasetBasic);
                row = utils::MergeStringHash(row, row3);

                rows.append(row);

                /* get the keys */
                keys.append(row.keys());
            }
        }
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"Subject.ID", "Study.Number", "Series.Number"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str = utils::Print("No series found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintObservations ------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Print all of the observations for a given subjectRowID
 * @param subjectRowID The subjectRowID
 * @param printFormat One of the PrintFormat enumerations
 */
QString squirrel::PrintObservations(DatasetType dataType, PrintFormat printFormat, qint64 subjectRowID) {
    QString str;

    QList <squirrelObservation> observations = GetObservationList(subjectRowID);
    int count = observations.size();
    if (count > 0) {

        /* get the data */
        QList <QStringHash> rows;
        QStringList keys;
        foreach (squirrelObservation o, observations) {
            if (o.Get()) {
                QStringHash row = o.GetData(dataType);

                /* add in subject information */
                squirrelSubject subj = GetSubject(o.subjectRowID);
                subj.Get();
                QStringHash row2 = subj.GetData(dataType == DatasetID ? DatasetID : DatasetBasic);
                row = utils::MergeStringHash(row, row2);

                rows.append(row);

                /* get the keys */
                keys.append(row.keys());
            }
        }
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"Subject.ID"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str += utils::Print("No observations found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintInterventions ----------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print all of the interventions for a given subjectRowID
 * @param subjectRowID The subjectRowID
 * @param printFormat One of the PrintFormat enumerations
 */
QString squirrel::PrintInterventions(DatasetType dataType, PrintFormat printFormat, qint64 subjectRowID) {
    QString str;

    QList <squirrelIntervention> interventions = GetInterventionList(subjectRowID);
    int count = interventions.size();
    if (count > 0) {

        /* get the data */
        QList <QStringHash> rows;
        QStringList keys;
        foreach (squirrelIntervention i, interventions) {
            if (i.Get()) {
                QStringHash row = i.GetData(dataType);

                /* add in subject information */
                squirrelSubject subj = GetSubject(i.subjectRowID);
                subj.Get();
                QStringHash row2 = subj.GetData(dataType == DatasetID ? DatasetID : DatasetBasic);
                row = utils::MergeStringHash(row, row2);

                rows.append(row);

                /* get the keys */
                keys.append(row.keys());
            }
        }
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"Subject.ID"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str += utils::Print("No interventions found");

    return str;


    // QString str;

    // QList <squirrelIntervention> interventions = GetInterventionList(subjectRowID);
    // QStringList interventionNames;
    // foreach (squirrelIntervention o, interventions) {
    //     if (o.Get()) {
    //         if (printFormat == PrintFormat::Details)
    //             str += o.PrintIntervention();
    //         else
    //             interventionNames.append(o.InterventionName);
    //     }
    // }
    // if (printFormat == PrintFormat::Details)
    //     str += utils::Print("Interventions: " + interventionNames.join(" "));

    // return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintExperiments ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print a list of experiments to stdout
 * @param details true to print details, false to print list of pipeline names
 */
QString squirrel::PrintExperiments(PrintFormat printFormat) {
    QString str;

    QList <squirrelExperiment> exps = GetExperimentList();
    QStringList experimentNames;
    foreach (squirrelExperiment e, exps) {
        if (e.Get()) {
            if (printFormat == PrintFormat::Details)
                str += e.PrintExperiment();
            else if (printFormat == PrintFormat::List)
                experimentNames.append(e.ExperimentName);
        }
    }
    if (printFormat == PrintFormat::List)
        str += utils::Print("Experiments: " + experimentNames.join(" "));

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintPipelines --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print a list of pipelines to stdout
 * @param details true to print details, false to print list of pipeline names
 */
QString squirrel::PrintPipelines(PrintFormat printFormat) {
    QString str;

    QList <squirrelPipeline> pipelines = GetPipelineList();
    QStringList pipelineNames;
    foreach (squirrelPipeline p, pipelines) {
        if (p.Get()) {
            if (printFormat == PrintFormat::Details)
                str += p.PrintPipeline();
            else if (printFormat == PrintFormat::List)
                pipelineNames.append(p.PipelineName);
        }
    }
    if (printFormat == PrintFormat::List)
        str += utils::Print("Pipelines: " + pipelineNames.join(" "));

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintGroupAnalyses ----------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print a list of group analyses to stdout
 * @param details true to print details, false to print list of group analysis names
 */
QString squirrel::PrintGroupAnalyses(PrintFormat printFormat) {
    QString str;

    QList <squirrelGroupAnalysis> groupAnalyses = GetGroupAnalysisList();
    QStringList groupAnalysisNames;
    foreach (squirrelGroupAnalysis g, groupAnalyses) {
        if (g.Get()) {
            if (printFormat == PrintFormat::Details)
                str += g.PrintGroupAnalysis();
            else if (printFormat == PrintFormat::List)
                groupAnalysisNames.append(g.GroupAnalysisName);
        }
    }
    if (printFormat == PrintFormat::List)
        str += utils::Print("GroupAnalysis: " + groupAnalysisNames.join(" "));

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintDataDictionary ---------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print a list of data dictionaries to stdout
 * @param details `true` to print details, `false` otherwise
 * @return The string that was printed to stdout
 */
QString squirrel::PrintDataDictionary(PrintFormat printFormat) {
    QString str;

    QList <squirrelDataDictionary> dataDictionaries = GetDataDictionaryList();
    if (dataDictionaries.size() > 0) {
        /* always print the dictionary along with its child DataDictionaryItems */
        foreach (squirrelDataDictionary d, dataDictionaries) {
            if (d.Get())
                str += d.PrintDataDictionary();
        }
    }
    else
        str += utils::Print("No data dictionaries found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintAnalyses ---------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print a list of studies to the stdout
 * @param subjectID the subject ID to print studies for
 * @param details true to print details, false to print list of study numbers
 */
QString squirrel::PrintAnalyses(DatasetType dataType, PrintFormat printFormat, qint64 studyRowID, qint64 subjectRowID) {
    QString str;

    /* all analyses in one study, all analyses for one subject, or all analyses in the package */
    QList<squirrelAnalysis> analyses;
    if ((studyRowID < 0) && (subjectRowID >= 0)) {
        foreach (squirrelStudy study, GetStudyList(subjectRowID))
            analyses.append(GetAnalysisList(study.GetObjectID()));
    }
    else
        analyses = GetAnalysisList(studyRowID);
    int count = analyses.size();
    if (count > 0) {

        /* get the data */
        QList<QStringHash> rows;
        QStringList keys;
        foreach (squirrelAnalysis a, analyses) {
            if (a.Get()) {
                QStringHash row = a.GetData(dataType);

                /* add parent subject and study identifiers */
                row["Subject.ID"] = a.parentSubjectID;
                row["Study.Number"] = QString("%1").arg(a.parentStudyNumber);

                rows.append(row);
                keys.append(row.keys());
            }
        }
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"Subject.ID", "Study.Number", "Analysis.PipelineName"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str = utils::Print("No analyses found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintExperiments --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print the experiments as a table or CSV
 * @param dataType the dataset type (ID, basic, or full)
 * @param printFormat List (table) or CSV
 * @return the string that was printed to stdout
 */
QString squirrel::PrintExperiments(DatasetType dataType, PrintFormat printFormat) {
    QString str;

    QList<squirrelExperiment> objects = GetExperimentList();
    if (objects.size() > 0) {
        QList<QStringHash> rows;
        QStringList keys;
        foreach (squirrelExperiment o, objects) {
            if (o.Get()) {
                QStringHash row = o.GetData(dataType);
                rows.append(row);
                keys.append(row.keys());
            }
        }
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"Experiment.ExperimentName"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str = utils::Print("No experiments found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintPipelines ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print the pipelines as a table or CSV
 * @param dataType the dataset type (ID, basic, or full)
 * @param printFormat List (table) or CSV
 * @return the string that was printed to stdout
 */
QString squirrel::PrintPipelines(DatasetType dataType, PrintFormat printFormat) {
    QString str;

    QList<squirrelPipeline> objects = GetPipelineList();
    if (objects.size() > 0) {
        QList<QStringHash> rows;
        QStringList keys;
        foreach (squirrelPipeline o, objects) {
            if (o.Get()) {
                QStringHash row = o.GetData(dataType);
                rows.append(row);
                keys.append(row.keys());
            }
        }
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"Pipeline.PipelineName"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str = utils::Print("No pipelines found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintGroupAnalyses ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print the group analyses as a table or CSV
 * @param dataType the dataset type (ID, basic, or full)
 * @param printFormat List (table) or CSV
 * @return the string that was printed to stdout
 */
QString squirrel::PrintGroupAnalyses(DatasetType dataType, PrintFormat printFormat) {
    QString str;

    QList<squirrelGroupAnalysis> objects = GetGroupAnalysisList();
    if (objects.size() > 0) {
        QList<QStringHash> rows;
        QStringList keys;
        foreach (squirrelGroupAnalysis o, objects) {
            if (o.Get()) {
                QStringHash row = o.GetData(dataType);
                rows.append(row);
                keys.append(row.keys());
            }
        }
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"GroupAnalysis.GroupAnalysisName"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str = utils::Print("No group analyses found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintDataDictionary ------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Print the data dictionaries as a table or CSV
 * @param dataType the dataset type (ID, basic, or full)
 * @param printFormat List (table) or CSV
 * @return the string that was printed to stdout
 */
QString squirrel::PrintDataDictionary(DatasetType dataType, PrintFormat printFormat) {
    QString str;

    QList<squirrelDataDictionary> objects = GetDataDictionaryList();
    if (objects.size() > 0) {
        QList<QStringHash> rows;
        QStringList keys;
        foreach (squirrelDataDictionary o, objects) {
            if (o.Get()) {
                QStringHash row = o.GetData(dataType);
                rows.append(row);
                keys.append(row.keys());
            }
        }
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"DataDictionary.DataDictionaryName"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str = utils::Print("No data dictionaries found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintDataDictionaryItems ----------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Print the items of all data dictionaries as a table or CSV
 * @param dataType the dataset type (ID, basic, or full)
 * @param printFormat List (table) or CSV
 * @return the string that was printed to stdout
 */
QString squirrel::PrintDataDictionaryItems(DatasetType dataType, PrintFormat printFormat) {
    QString str;

    QList<QStringHash> rows;
    QStringList keys;
    foreach (squirrelDataDictionary d, GetDataDictionaryList()) {
        if (d.Get()) {
            foreach (dataDictionaryItem item, d.dictItems) {
                QStringHash row = d.GetItemData(item, dataType);
                rows.append(row);
                keys.append(row.keys());
            }
        }
    }

    if (rows.size() > 0) {
        keys.removeDuplicates();
        keys.sort();

        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"DataDictionary.DataDictionaryName", "DataDictionaryItem.VariableName"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str = utils::Print("No data dictionary items found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- PrintParams ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Print the series parameters (params.json) as one row per key/value pair. Params
 * are only loaded by a full (non-quick) read
 * @param printFormat List (table) or CSV
 * @param studyRowID limit to this study, or -1
 * @param subjectRowID limit to this subject when studyRowID is -1, or -1 for all series
 * @param seriesNum limit to this series number, or -1 for all series
 * @return the string that was printed to stdout
 */
QString squirrel::PrintParams(PrintFormat printFormat, qint64 studyRowID, qint64 subjectRowID, int seriesNum) {
    QString str;

    QList <squirrelSeries> series;
    if ((studyRowID < 0) && (subjectRowID >= 0)) {
        foreach (squirrelStudy study, GetStudyList(subjectRowID))
            series.append(GetSeriesList(study.GetObjectID()));
    }
    else
        series = GetSeriesList(studyRowID);

    QList<QStringHash> rows;
    foreach (squirrelSeries s, series) {
        if ((seriesNum > 0) && (s.SeriesNumber != seriesNum))
            continue;

        squirrelStudy stud = GetStudy(s.studyRowID);
        stud.Get();
        squirrelSubject subj = GetSubject(s.subjectRowID);
        subj.Get();

        QStringList paramKeys = s.params.keys();
        paramKeys.sort();
        foreach (QString key, paramKeys) {
            QStringHash row;
            row["Subject.ID"] = subj.ID;
            row["Study.Number"] = QString("%1").arg(stud.StudyNumber);
            row["Series.Number"] = QString("%1").arg(s.SeriesNumber);
            row["Param.Key"] = key;
            row["Param.Value"] = s.params.value(key);
            rows.append(row);
        }
    }

    if (rows.size() > 0) {
        QStringList keys = {"Subject.ID", "Study.Number", "Series.Number", "Param.Key", "Param.Value"};
        if (printFormat == List)
            str = utils::PrintTable(keys, rows, {"Subject.ID", "Study.Number", "Series.Number"});
        else
            str = utils::PrintData(printFormat, keys, rows);
    }
    else
        str = utils::Print("No params found");

    return str;
}


/* ------------------------------------------------------------ */
/* ----- GetExperimentList ------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Get a list of experiment objects
 * @return list of all experiments
 */
QList<squirrelExperiment> squirrel::GetExperimentList() {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    QList<squirrelExperiment> list;
    q.prepare("select ExperimentRowID from Experiment");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        squirrelExperiment e(databaseUUID);
        e.SetObjectID(q.value("ExperimentRowID").toLongLong());
        if (e.Get()) {
            list.append(e);
        }
    }

    return list;
}


/* ------------------------------------------------------------ */
/* ----- GetPipelineList -------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief squirrel::GetPipelineList
 * @return list of all pipelines
 */
QList<squirrelPipeline> squirrel::GetPipelineList() {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    QList<squirrelPipeline> list;
    q.prepare("select PipelineRowID from Pipeline");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        squirrelPipeline p(databaseUUID);
        p.SetObjectID(q.value("PipelineRowID").toLongLong());
        if (p.Get()) {
            list.append(p);
        }
    }
    return list;
}


/* ------------------------------------------------------------ */
/* ----- GetSubjectList --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a list of all subject objects in the package
 * @return list of all subjects
 */
QList<squirrelSubject> squirrel::GetSubjectList() {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    QList<squirrelSubject> list;
    q.prepare("select * from Subject order by ID asc, SequenceNumber asc");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        squirrelSubject s(databaseUUID);
        s.Populate(q);
        s.SetDirFormat(SubjectDirFormat, StudyDirFormat, SeriesDirFormat);
        list.append(s);
    }

    return list;
}


/* ------------------------------------------------------------ */
/* ----- GetStudyList ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get list of all study objects for a specified subject
 * @param subjectRowID database row ID of the subject
 * @return list of studies
 */
QList<squirrelStudy> squirrel::GetStudyList(qint64 subjectRowID) {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    QList<squirrelStudy> list;
    if (subjectRowID < 0) {
        q.prepare("select Study.*, Subject.ID as ParentSubjectID, Subject.SequenceNumber as ParentSubjectSeqNum from Study left join Subject on Study.SubjectRowID = Subject.SubjectRowID order by StudyNumber asc, Study.SequenceNumber asc");
    }
    else {
        q.prepare("select Study.*, Subject.ID as ParentSubjectID, Subject.SequenceNumber as ParentSubjectSeqNum from Study left join Subject on Study.SubjectRowID = Subject.SubjectRowID where Study.SubjectRowID = :id order by StudyNumber asc, Study.SequenceNumber asc");
        q.bindValue(":id", subjectRowID);
    }
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        squirrelStudy s(databaseUUID);
        s.Populate(q);
        s.parentSubjectID = q.value("ParentSubjectID").toString();
        s.parentSubjectSeqNum = q.value("ParentSubjectSeqNum").toInt();
        s.SetDirFormat(SubjectDirFormat, StudyDirFormat, SeriesDirFormat);
        list.append(s);
    }
    return list;
}


/* ------------------------------------------------------------ */
/* ----- GetSeriesList ---------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get list of all series objects for a specified study
 * @param studyRowID database row ID of the study
 * @return list of series
 */
QList<squirrelSeries> squirrel::GetSeriesList(qint64 studyRowID) {
    QSqlDatabase db = QSqlDatabase::database(databaseUUID);
    QList<squirrelSeries> list;

    /* batch-load params for the entire study (or all series when studyRowID < 0) */
    QHash<qint64, QHash<QString,QString>> batchParams;
    {
        QSqlQuery qp(db);
        if (studyRowID < 0)
            qp.prepare("select * from Params");
        else
            qp.prepare("select p.* from Params p join Series s on p.SeriesRowID = s.SeriesRowID where s.StudyRowID = :id");
        if (studyRowID >= 0) qp.bindValue(":id", studyRowID);
        utils::SQLQuery(qp, __FUNCTION__, __FILE__, __LINE__);
        while (qp.next())
            batchParams[qp.value("SeriesRowID").toLongLong()][qp.value("ParamKey").toString()] = qp.value("ParamValue").toString();
    }

    /* batch-load staged files (both Series and BehSeries) for the entire study */
    QHash<qint64, QStringList> batchStaged, batchStagedBeh;
    {
        QSqlQuery qs(db);
        if (studyRowID < 0)
            qs.prepare("select * from StagedFiles where ObjectType = 'Series' or ObjectType = 'BehSeries'");
        else
            qs.prepare("select sf.* from StagedFiles sf join Series s on sf.ObjectRowID = s.SeriesRowID where s.StudyRowID = :id and (sf.ObjectType = 'Series' or sf.ObjectType = 'BehSeries')");
        if (studyRowID >= 0) qs.bindValue(":id", studyRowID);
        utils::SQLQuery(qs, __FUNCTION__, __FILE__, __LINE__);
        while (qs.next()) {
            qint64 sid = qs.value("ObjectRowID").toLongLong();
            if (qs.value("ObjectType").toString() == "Series")
                batchStaged[sid].append(qs.value("StagedPath").toString());
            else
                batchStagedBeh[sid].append(qs.value("StagedPath").toString());
        }
    }

    QSqlQuery q(db);
    if (studyRowID < 0) {
        q.prepare("select Series.*, Study.SubjectRowID, Study.StudyNumber as ParentStudyNumber, Study.SequenceNumber as ParentStudySeqNum, Subject.ID as ParentSubjectID, Subject.SequenceNumber as ParentSubjectSeqNum from Series left join Study on Series.StudyRowID = Study.StudyRowID left join Subject on Study.SubjectRowID = Subject.SubjectRowID order by SeriesNumber asc, Series.SequenceNumber");
    }
    else {
        q.prepare("select Series.*, Study.SubjectRowID, Study.StudyNumber as ParentStudyNumber, Study.SequenceNumber as ParentStudySeqNum, Subject.ID as ParentSubjectID, Subject.SequenceNumber as ParentSubjectSeqNum from Series left join Study on Series.StudyRowID = Study.StudyRowID left join Subject on Study.SubjectRowID = Subject.SubjectRowID where Series.StudyRowID = :id order by SeriesNumber asc, Series.SequenceNumber");
        q.bindValue(":id", studyRowID);
    }
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        squirrelSeries s(databaseUUID);
        s.Populate(q);
        s.parentSubjectID = q.value("ParentSubjectID").toString();
        s.parentSubjectSeqNum = q.value("ParentSubjectSeqNum").toInt();
        s.parentStudyNumber = q.value("ParentStudyNumber").toInt();
        s.parentStudySeqNum = q.value("ParentStudySeqNum").toInt();
        qint64 sid = s.GetObjectID();
        s.params = batchParams.value(sid);
        s.stagedFiles = batchStaged.value(sid);
        s.stagedBehFiles = batchStagedBeh.value(sid);
        s.SetDirFormat(SubjectDirFormat, StudyDirFormat, SeriesDirFormat);
        list.append(s);
        Debug(QString("Found SeriesNumber [%1]").arg(s.SeriesNumber), __FUNCTION__);
    }
    Debug(QString("Found [%1] series for StudyRowID [%2]").arg(list.size()).arg(studyRowID), __FUNCTION__);
    return list;
}


/* ------------------------------------------------------------ */
/* ----- GetAnalysisList -------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get list of all Analysis objects for the specified study
 * @param studyRowID of the parent study
 * @return QList of squirrelAnalysis objects
 */
QList<squirrelAnalysis> squirrel::GetAnalysisList(qint64 studyRowID) {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    QList<squirrelAnalysis> list;
    if (studyRowID < 0) {
        q.prepare("select a.*, b.PipelineName, c.StudyNumber as ParentStudyNumber, c.SequenceNumber as ParentStudySeqNum, c.SubjectRowID, d.ID as ParentSubjectID, d.SequenceNumber as ParentSubjectSeqNum from Analysis a left join Pipeline b on a.PipelineRowID = b.PipelineRowID left join Study c on a.StudyRowID = c.StudyRowID left join Subject d on c.SubjectRowID = d.SubjectRowID");
    } else {
        q.prepare("select a.*, b.PipelineName, c.StudyNumber as ParentStudyNumber, c.SequenceNumber as ParentStudySeqNum, c.SubjectRowID, d.ID as ParentSubjectID, d.SequenceNumber as ParentSubjectSeqNum from Analysis a left join Pipeline b on a.PipelineRowID = b.PipelineRowID left join Study c on a.StudyRowID = c.StudyRowID left join Subject d on c.SubjectRowID = d.SubjectRowID where a.StudyRowID = :id");
        q.bindValue(":id", studyRowID);
    }
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        squirrelAnalysis a(databaseUUID);
        a.Populate(q);
        a.parentSubjectID = q.value("ParentSubjectID").toString();
        a.parentSubjectSeqNum = q.value("ParentSubjectSeqNum").toInt();
        a.parentStudyNumber = q.value("ParentStudyNumber").toInt();
        a.parentStudySeqNum = q.value("ParentStudySeqNum").toInt();
        a.SetDirFormat(SubjectDirFormat, StudyDirFormat);
        list.append(a);
    }

    return list;
}


/* ------------------------------------------------------------ */
/* ----- GetObservationList ----------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a list of all Observation objects for a subject
 * @param subjectRowID of the parent subject
 * @return QList of squirrelObservation objects
 */
QList<squirrelObservation> squirrel::GetObservationList(qint64 subjectRowID) {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    QList<squirrelObservation> list;
    if (subjectRowID < 0) {
        q.prepare("select * from Observation order by InstrumentName asc, ObservationName asc");
    }
    else {
        q.prepare("select * from Observation where SubjectRowID = :id order by SequenceNumber");
        q.bindValue(":id", subjectRowID);
    }
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        squirrelObservation m(databaseUUID);
        m.Populate(q);
        list.append(m);
    }
    return list;
}


/* ------------------------------------------------------------ */
/* ----- GetInterventionList ---------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a list of all Intervention objects
 * @param subjectRowID
 * @return list of all squirrelIntervention objects
 */
QList<squirrelIntervention> squirrel::GetInterventionList(qint64 subjectRowID) {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    QList<squirrelIntervention> list;
    if (subjectRowID < 0) {
        q.prepare("select * from Intervention order by InterventionName asc");
    }
    else {
        q.prepare("select * from Intervention where SubjectRowID = :id order by SequenceNumber");
        q.bindValue(":id", subjectRowID);
    }
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        squirrelIntervention d(databaseUUID);
        d.Populate(q);
        list.append(d);
    }
    return list;
}


/* ------------------------------------------------------------ */
/* ----- CountStudies/CountSeries/CountObservations/ ----------- */
/* ----- CountInterventions ------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Row counts for a parent object, without constructing every child
 * row's full object. Packages with very large child tables (e.g. hundreds of
 * thousands of Observation rows) make Get*List() far too slow to call just to
 * read its size() - these run a plain "select count(*)" instead.
 */
qint64 squirrel::CountStudies(qint64 subjectRowID) {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select count(*) from Study where SubjectRowID = :id");
    q.bindValue(":id", subjectRowID);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    return q.next() ? q.value(0).toLongLong() : 0;
}

qint64 squirrel::CountSeries(qint64 studyRowID) {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select count(*) from Series where StudyRowID = :id");
    q.bindValue(":id", studyRowID);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    return q.next() ? q.value(0).toLongLong() : 0;
}

qint64 squirrel::CountObservations(qint64 subjectRowID) {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select count(*) from Observation where SubjectRowID = :id");
    q.bindValue(":id", subjectRowID);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    return q.next() ? q.value(0).toLongLong() : 0;
}

qint64 squirrel::CountInterventions(qint64 subjectRowID) {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select count(*) from Intervention where SubjectRowID = :id");
    q.bindValue(":id", subjectRowID);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    return q.next() ? q.value(0).toLongLong() : 0;
}


/* ------------------------------------------------------------ */
/* ----- GetGroupAnalysisList --------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a list of all GroupAnalysis objects
 * @return list of all groupAnalysis objects
 */
QList<squirrelGroupAnalysis> squirrel::GetGroupAnalysisList() {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    QList<squirrelGroupAnalysis> list;
    q.prepare("select GroupAnalysisRowID from GroupAnalysis");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        squirrelGroupAnalysis g(databaseUUID);
        g.SetObjectID(q.value("GroupAnalysisRowID").toLongLong());
        if (g.Get()) {
            list.append(g);
        }
    }
    return list;
}


/* ------------------------------------------------------------ */
/* ----- GetDataDictionaryList -------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a list of all DataDictionary objects
 * @return list of all dataDictionary objects
 */
QList<squirrelDataDictionary> squirrel::GetDataDictionaryList() {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    QList<squirrelDataDictionary> list;
    q.prepare("select DataDictionaryRowID from DataDictionary");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        squirrelDataDictionary s(databaseUUID);
        s.SetObjectID(q.value("DataDictionaryRowID").toInt());
        if (s.Get()) {
            list.append(s);
        }
    }
    return list;
}


/* ------------------------------------------------------------ */
/* ----- GetSubject ------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a single subject object by `subjectRowID`
 * @param subjectRowID
 * @return The `squirrelSubject` object
 */
squirrelSubject squirrel::GetSubject(qint64 subjectRowID) {
    squirrelSubject s(databaseUUID);
    s.SetObjectID(subjectRowID);
    s.Get();

    return s;
}


/* ------------------------------------------------------------ */
/* ----- GetStudy --------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a single study object by `studyRowID`
 * @param studyRowID
 * @return The `squirrelStudy` object
 */
squirrelStudy squirrel::GetStudy(qint64 studyRowID) {
    squirrelStudy s(databaseUUID);
    s.SetObjectID(studyRowID);
    s.Get();

    return s;
}


/* ------------------------------------------------------------ */
/* ----- GetSeries -------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a single series object by `seriesRowID`
 * @param seriesRowID
 * @return The `squirrelSeries` object
 */
squirrelSeries squirrel::GetSeries(qint64 seriesRowID) {
    squirrelSeries s(databaseUUID);
    s.SetObjectID(seriesRowID);
    s.Get();

    return s;
}


/* ------------------------------------------------------------ */
/* ----- GetAnalysis ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Get a single analysis object by `analysisRowID`
 * @param analysisRowID
 * @return The `squirrelAnalysis` object
 */
squirrelAnalysis squirrel::GetAnalysis(qint64 analysisRowID) {
    squirrelAnalysis a(databaseUUID);
    a.SetObjectID(analysisRowID);
    a.Get();

    return a;
}


/* ------------------------------------------------------------ */
/* ----- GetIntervention -------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a single intervention object by `interventionRowID`
 * @param interventionRowID
 * @return The `squirrelIntervention` object
 */
squirrelIntervention squirrel::GetIntervention(qint64 interventionRowID) {
    squirrelIntervention i(databaseUUID);
    i.SetObjectID(interventionRowID);
    i.Get();

    return i;
}


/* ------------------------------------------------------------ */
/* ----- GetObservation --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a single observation object by `observationRowID`
 * @param observationRowID
 * @return The `squirrelObservation` object
 */
squirrelObservation squirrel::GetObservation(qint64 observationRowID) {
    squirrelObservation o(databaseUUID);
    o.SetObjectID(observationRowID);
    o.Get();

    return o;
}


/* ------------------------------------------------------------ */
/* ----- GetGroupAnalysis ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief squirrel::GetGroupAnalysis
 * @param groupAnalysisRowID
 * @return
 */
squirrelGroupAnalysis squirrel::GetGroupAnalysis(qint64 groupAnalysisRowID) {
    squirrelGroupAnalysis g(databaseUUID);
    g.SetObjectID(groupAnalysisRowID);
    g.Get();

    return g;
}


/* ------------------------------------------------------------ */
/* ----- GetDataDictionary ------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief squirrel::GetDataDictionary
 * @param dataDictionaryRowID
 * @return
 */
squirrelDataDictionary squirrel::GetDataDictionary(qint64 dataDictionaryRowID) {
    squirrelDataDictionary d(databaseUUID);
    d.SetObjectID(dataDictionaryRowID);
    d.Get();

    return d;
}


/* ------------------------------------------------------------ */
/* ----- GetExperiment ---------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief squirrel::GetExperiment
 * @param experimentRowID
 * @return
 */
squirrelExperiment squirrel::GetExperiment(qint64 experimentRowID) {
    squirrelExperiment e(databaseUUID);
    e.SetObjectID(experimentRowID);
    e.Get();

    return e;
}


/* ------------------------------------------------------------ */
/* ----- GetPipeline ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief squirrel::GetPipeline
 * @param pipelineRowID
 * @return
 */
squirrelPipeline squirrel::GetPipeline(qint64 pipelineRowID) {
    squirrelPipeline p(databaseUUID);
    p.SetObjectID(pipelineRowID);
    p.Get();

    return p;
}


/* ------------------------------------------------------------ */
/* ----- FindSubject ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Find a Subject by subject ID
 * @param id the SubjectID field
 * @return the database rowID of the subject if found, -1 otherwise
 */
qint64 squirrel::FindSubject(QString id) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select SubjectRowID from Subject where ID = :id");
    q.bindValue(":id", id);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("SubjectRowID").toLongLong();
        Debug(QString("Searched for SubjectID [%1] and found SubjectRowID [%2]").arg(id).arg(rowid));
    }
    else {
        Debug(QString("Could not find SubjectID [%1]").arg(id));
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindStudy -------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Find a Study by subject ID and study number
 * @param subjectID Subject ID to search for
 * @param studyNum Study number to search for
 * @return the database row ID
 */
qint64 squirrel::FindStudy(QString subjectID, int studyNum) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select a.StudyRowID from Study a left join Subject b on a.SubjectRowID = b.SubjectRowID where a.StudyNumber = :studynum and b.ID = :id");
    q.bindValue(":studynum", studyNum);
    q.bindValue(":id", subjectID);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("StudyRowID").toLongLong();
        Debug(QString("Searched for study using SubjectID, StudyNumber [%1], [%2] and found StudyRowID [%3]").arg(subjectID).arg(studyNum).arg(rowid), __FUNCTION__);
    }
    else {
        Debug(QString("Could not find study, using SubjectID, StudyNumber [%1], [%2]").arg(subjectID).arg(studyNum), __FUNCTION__);
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindStudyByUID --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Find a Study by the DICOM StudyUID field
 * @param studyUID The DICOM StudyUID field to search for
 * @return the database row ID
 */
qint64 squirrel::FindStudyByUID(QString studyUID) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select StudyRowID from Study where StudyUID = :studyuid");
    q.bindValue(":studyuid", studyUID);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        q.first();
        rowid = q.value("StudyRowID").toLongLong();
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindSeries ------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Find a Series by subject ID, study number, and series number
 * @param subjectID Subject ID to search for
 * @param studyNum Study number to search for
 * @param seriesNum Series number to search for
 * @return The database rowid
 */
qint64 squirrel::FindSeries(QString subjectID, int studyNum, int seriesNum) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select * from Series a left join Study b on a.StudyRowID = b.StudyRowID left join Subject c on b.SubjectRowID = c.SubjectRowID where a.SeriesNumber = :seriesnum and b.StudyNumber = :studynum and c.ID = :id");
    q.bindValue(":seriesnum", seriesNum);
    q.bindValue(":studynum", studyNum);
    q.bindValue(":id", subjectID);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("SeriesRowID").toLongLong();
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindSeriesByUID -------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Find a Series by the DICOM SeriesUID field
 * @param seriesUID DICOM SeriesUID field to search by
 * @return The database rowid
 */
qint64 squirrel::FindSeriesByUID(QString seriesUID) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select SeriesRowID from Series where SeriesUID = :seriesuid");
    q.bindValue(":seriesuid", seriesUID);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("SeriesRowID").toLongLong();
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindAnalysis ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Find an Anlaysis using subject ID, study number, and analysis name
 * @param subjectID Subject ID to search by
 * @param studyNum Study number to search by
 * @param analysisName Analysis name to search
 * @return The database rowid
 */
qint64 squirrel::FindAnalysis(QString subjectID, int studyNum, QString analysisName) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select AnalysisRowID from Analysis a left join Study b on a.StudyRowID = b.StudyRowID left join Subject c on b.SubjectRowID = c.SubjectRowID where a.AnalysisName = :analysisname and b.StudyNumber = :studynum and c.ID = :id");
    q.bindValue(":analysisname", analysisName);
    q.bindValue(":studynum", studyNum);
    q.bindValue(":id", subjectID);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("AnalysisRowID").toLongLong();
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindExperiment --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Find an Experiment by name
 * @param experimentName Experiment name to search for
 * @return The database rowid
 */
qint64 squirrel::FindExperiment(QString experimentName) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select ExperimentRowID from Experiment where ExperimentName = :experimentName");
    q.bindValue(":experimentName", experimentName);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("ExperimentRowID").toLongLong();
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindPipeline ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Find a Pipeline by name, and optionally by version
 * @param pipelineName Pipeline name to search for
 * @param pipelineVersion Pipeline version to match. If <= 0, version is ignored and the first matching pipeline is returned
 * @return The database rowid
 */
qint64 squirrel::FindPipeline(QString pipelineName, int pipelineVersion) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    if (pipelineVersion > 0) {
        q.prepare("select PipelineRowID from Pipeline where PipelineName = :pipelineName and PipelineVersion = :pipelineVersion order by PipelineRowID asc");
        q.bindValue(":pipelineName", pipelineName);
        q.bindValue(":pipelineVersion", pipelineVersion);
    }
    else {
        q.prepare("select PipelineRowID from Pipeline where PipelineName = :pipelineName order by PipelineRowID asc");
        q.bindValue(":pipelineName", pipelineName);
    }
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("PipelineRowID").toLongLong();
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindGroupAnalysis ------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Find a GroupAnalysis by group analysis name
 * @param groupAnalysisName GroupAnalysis name to search for
 * @return The database rowid
 */
qint64 squirrel::FindGroupAnalysis(QString groupAnalysisName) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select GroupAnalysisRowID from GroupAnalysis where GroupAnalysisName = :groupAnalysisName");
    q.bindValue(":groupAnalysisName", groupAnalysisName);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("GroupAnalysisRowID").toLongLong();
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindDataDictionary ----------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Find a DataDictionary by data dictonary name
 * @param dataDictionaryName DataDictionary name to search for
 * @return The database rowid
 */
qint64 squirrel::FindDataDictionary(QString dataDictionaryName) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select DataDictionaryRowID from DataDictionary where DataDictionaryName = :dataDictionaryName");
    q.bindValue(":dataDictionaryName", dataDictionaryName);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("DataDictionaryRowID").toLongLong();
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindIntervention ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Find an intervention by subject ID, name, and start date
 * @param subjectID the subject's ID string
 * @param interventionName the intervention name
 * @param dateStart the start date of the intervention, in any form PartialDate accepts
 * @return the InterventionRowID of the first match (by sequence number), or -1 if not found
 */
qint64 squirrel::FindIntervention(QString subjectID, QString interventionName, QString dateStart) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    /* dates are stored in PartialDate's canonical form. Names and dates need not
       be unique (two year-only dates in the same year), so the first by
       sequence number is returned */
    q.prepare("select InterventionRowID from Intervention a left join Subject b on a.SubjectRowID = b.SubjectRowID where a.InterventionName = :InterventionName and b.ID = :SubjectID and a.DateStart = :DateStart order by a.SequenceNumber limit 1");
    q.bindValue(":InterventionName", interventionName);
    q.bindValue(":SubjectID", subjectID);
    q.bindValue(":DateStart", PartialDate::Normalize(dateStart));
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("InterventionRowID").toLongLong();
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- FindObservation -------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Find an observation by subject ID, name, and start date
 * @param subjectID the subject's ID string
 * @param observationName the observation name
 * @param dateStart the start date of the observation, in any form PartialDate accepts
 * @return the ObservationRowID of the first match (by sequence number), or -1 if not found
 */
qint64 squirrel::FindObservation(QString subjectID, QString observationName, QString dateStart) {
    qint64 rowid(-1);
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    /* dates are stored in PartialDate's canonical form. Names and dates need not
       be unique (two year-only dates in the same year), so the first by
       sequence number is returned */
    q.prepare("select ObservationRowID from Observation a left join Subject b on a.SubjectRowID = b.SubjectRowID where a.ObservationName = :ObservationName and b.ID = :SubjectID and a.DateStart = :DateStart order by a.SequenceNumber limit 1");
    q.bindValue(":ObservationName", observationName);
    q.bindValue(":SubjectID", subjectID);
    q.bindValue(":DateStart", PartialDate::Normalize(dateStart));
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        rowid = q.value("ObservationRowID").toLongLong();
    }
    return rowid;
}


/* ------------------------------------------------------------ */
/* ----- ExtractSubject --------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Extract an object from the archive into a directory on disk
 * @param object The object type
 * @param objectRowID The object rowID
 * @param outDir output directory
 * @param m output message describing the failure, if any
 * @param recursive `true` if all data should be extracted, recursively (studies and series). This is the default
 * @return `true` if successful, `false` otherwise
 */
bool squirrel::ExtractObject(ObjectType object, qint64 objectRowID, QString outDir, QString &m /*, bool recursive*/) {
    if (objectRowID < 0) {
        m = QString("Invalid object ID [%1]").arg(objectRowID);
        Log(m);
        return false;
    }

    QString virtualPath;
    QString jsonPath;
    QString j;
    if (object == Subject) {
        squirrelSubject s = GetSubject(objectRowID);
        virtualPath = s.VirtualPath();
        jsonPath = outDir + "/subject.json";
        QJsonDocument doc(s.ToJSON());
        j = doc.toJson();
    }
    else if (object == Study) {
        squirrelStudy s = GetStudy(objectRowID);
        virtualPath = s.VirtualPath();
        jsonPath = outDir + "/study.json";
        QJsonDocument doc(s.ToJSON());
        j = doc.toJson();
    }
    else if (object == Series) {
        squirrelSeries s = GetSeries(objectRowID);
        virtualPath = s.VirtualPath();
        jsonPath = outDir + "/series.json";
        QJsonDocument doc(s.ToJSON());
        j = doc.toJson();
    }
    else if (object == Analysis) {
        squirrelAnalysis a = GetAnalysis(objectRowID);
        virtualPath = a.VirtualPath();
        jsonPath = outDir + "/analysis.json";
        QJsonDocument doc(a.ToJSON());
        j = doc.toJson();
    }
    else if (object == Experiment) {
        squirrelExperiment e = GetExperiment(objectRowID);
        virtualPath = e.VirtualPath();
        jsonPath = outDir + "/experiment.json";
        QJsonDocument doc(e.ToJSON());
        j = doc.toJson();
    }
    else if (object == Pipeline) {
        squirrelPipeline p = GetPipeline(objectRowID);
        virtualPath = p.VirtualPath();
        jsonPath = outDir + "/pipeline.json";
        /* ToJSON() also writes the pipeline scripts under the directory it is given.
           The scripts are extracted from the archive below, so write these copies to
           a scratch directory and discard it */
        QString scratchDir;
        if (!MakeTempDir(scratchDir)) {
            m = "Unable to create a temporary directory to extract pipeline [" + p.PipelineName + "]";
            Log(m);
            return false;
        }
        QJsonDocument doc(p.ToJSON(scratchDir));
        j = doc.toJson();
        DeleteTempDir(scratchDir);
    }
    else if (object == GroupAnalysis) {
        squirrelGroupAnalysis g = GetGroupAnalysis(objectRowID);
        virtualPath = g.VirtualPath();
        jsonPath = outDir + "/groupanalysis.json";
        QJsonDocument doc(g.ToJSON());
        j = doc.toJson();
    }
    else if (object == DataDictionary) {
        squirrelDataDictionary d = GetDataDictionary(objectRowID);
        virtualPath = d.VirtualPath();
        jsonPath = outDir + "/datadictionary.json";
        QJsonDocument doc(d.ToJSON());
        j = doc.toJson();
    }
    else if (object == Observation) {
        squirrelObservation o = GetObservation(objectRowID);
        jsonPath = outDir + "/observation.json";
        QJsonDocument doc(o.ToJSON());
        j = doc.toJson();
    }
    else if (object == Intervention) {
        squirrelIntervention i = GetIntervention(objectRowID);
        jsonPath = outDir + "/intervention.json";
        QJsonDocument doc(i.ToJSON());
        j = doc.toJson();
    }
    else {
        m = "Unknown object type [" + ObjectTypeToString(object) + "]";
        Log(m);
        return false;
    }

    /* observations and interventions have no files in the archive, only their JSON */
    if (virtualPath.isEmpty()) {
        if (!utils::WriteTextFile(jsonPath, j)) {
            m = "Error writing " + jsonPath;
            Log(m);
            return false;
        }
        return true;
    }

    /* do the extraction to disk. ExtractArchiveFilesToDirectory() converts the
       pattern to the native separator */
    virtualPath += "/*";

    if (ExtractArchiveFilesToDirectory(packagePath, virtualPath, outDir, m)) {
        /* write out the JSON to disk for this object as well */
        if (!utils::WriteTextFile(jsonPath, j)) {
            m = "Error writing " + jsonPath;
            Log(m);
            return false;
        }

        return true;
    }
    else {
        Log(m);
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- ResequenceSubjects ----------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Resequences (renumbers) the subjects. Used when writing
 * package with sequential directory names instead of subject IDs.
 */
void squirrel::ResequenceSubjects() {

    ResequenceTable("Subject", "SubjectRowID", "", -1, "ID asc, SequenceNumber asc");
}


/* ------------------------------------------------------------ */
/* ----- ResequenceStudies ------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Renumber the sequence field for the studies associated with the subject
 * @param subjectRowID The subjectRowID of the parent
 */
void squirrel::ResequenceStudies(qint64 subjectRowID) {

    ResequenceTable("Study", "StudyRowID", "SubjectRowID", subjectRowID, "StudyNumber asc, SequenceNumber asc");
}


/* ------------------------------------------------------------ */
/* ----- ResequenceSeries ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Resequence the series numbers for a specified study
 * @param studyRowID The studyRowID to resequence
 */
void squirrel::ResequenceSeries(qint64 studyRowID) {

    ResequenceTable("Series", "SeriesRowID", "StudyRowID", studyRowID, "SeriesNumber asc, SequenceNumber asc");
}


/* ------------------------------------------------------------ */
/* ----- ResequenceAll ---------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Resequence all subjects, the studies of each subject, and the series of
 * each study. Call after anything that changes a subject ID, study number, or
 * series number, so the sequence numbers match what a fresh read would assign
 */
void squirrel::ResequenceAll() {

    ResequenceSubjects();

    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select SubjectRowID from Subject");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next())
        ResequenceStudies(q.value(0).toLongLong());

    q.prepare("select StudyRowID from Study");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next())
        ResequenceSeries(q.value(0).toLongLong());
}


/* ------------------------------------------------------------ */
/* ----- ResequenceTable -------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Renumber the SequenceNumber column of a table, in place
 * @param table Table to renumber, ex `Series`
 * @param pkCol Primary key column of the table, ex `SeriesRowID`
 * @param parentCol Column pointing at the parent object, ex `StudyRowID`. Leave blank to renumber the whole table
 * @param parentRowID rowID of the parent object. Ignored if parentCol is blank
 * @param orderBy `order by` clause determining the new sequence
 *
 * This only touches the SequenceNumber column. It deliberately avoids
 * loading and re-Store()ing each object, because an object Store() also
 * rewrites that object's params and staged file lists. Resequencing after
 * every added object then costs O(n^2) in rows written, which is enough
 * to stall a large package export for hours.
 */
void squirrel::ResequenceTable(QString table, QString pkCol, QString parentCol, qint64 parentRowID, QString orderBy) {

    QSqlDatabase resequenceDb = QSqlDatabase::database(databaseUUID);

    /* get the rowIDs in their new sequence order */
    QSqlQuery q(resequenceDb);
    if (parentCol.isEmpty() || (parentRowID < 0)) {
        q.prepare(QString("select %1 from %2 order by %3").arg(pkCol).arg(table).arg(orderBy));
    }
    else {
        q.prepare(QString("select %1 from %2 where %3 = :parentid order by %4").arg(pkCol).arg(table).arg(parentCol).arg(orderBy));
        q.bindValue(":parentid", parentRowID);
    }
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

    QList<qint64> rowIDs;
    while (q.next())
        rowIDs.append(q.value(0).toLongLong());

    /* ... and renumber them */
    QSqlQuery u(resequenceDb);
    u.prepare(QString("update %1 set SequenceNumber = :seq where %2 = :id").arg(table).arg(pkCol));
    int i = 1;
    foreach (qint64 rowID, rowIDs) {
        u.bindValue(":seq", i);
        u.bindValue(":id", rowID);
        utils::SQLQuery(u, __FUNCTION__, __FILE__, __LINE__);
        i++;
    }

    Debug(QString("Resequenced [%1] rows in table [%2]").arg(rowIDs.size()).arg(table), __FUNCTION__);
}


/* ------------------------------------------------------------ */
/* ----- RemoveObject ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Remove an object and child objects from the package
 * @param object Possible object types `subject`, `study`, `series`, `analysis`, `experiment`, `intervention`, `observation`, `pipeline`, `datadictionary`, `groupanalysis`
 * @param objectRowID object database rowID
 * @return true if successful, false otherwise
 */
bool squirrel::RemoveObject(ObjectType object, qint64 objectRowID) {
    if (object == Subject) {
        /* get list of studies associated with this subject, and delete them */
        QSqlQuery q(QSqlDatabase::database(databaseUUID));
        q.prepare("select StudyRowID from Study where SubjectRowID = :subjectRowID");
        q.bindValue(":subjectRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        while (q.next()) {
            if (!RemoveObject(Study, q.value("StudyRowID").toLongLong()))
                return false;
        }

        /* remove Interventions associated with this subject */
        q.prepare("delete from Intervention where SubjectRowID = :subjectRowID");
        q.bindValue(":subjectRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        /* remove all observations associated with this subject */
        q.prepare("delete from Observation where SubjectRowID = :subjectRowID");
        q.bindValue(":subjectRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        /* remove the files, if any from the archive */
        if (fileMode == ExistingPackage) {
            /* same path rules as the writers, including the 'seq' directory formats */
            QString subjectArchivePath = GetDataPaths().value(QString("Subject:%1").arg(objectRowID));
            QString m;
            if (!RemoveDirectoryFromArchive(subjectArchivePath, packagePath, m))
                return false;
        }

        /* remove the subject */
        q.prepare("delete from Subject where SubjectRowID = :subjectRowID");
        q.bindValue(":subjectRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        return true;
    }
    else if (object == Study) {
        /* get list of studies associated with this subject, and delete them */
        QSqlQuery q(QSqlDatabase::database(databaseUUID));
        q.prepare("select SeriesRowID from Series where StudyRowID = :studyRowID");
        q.bindValue(":studyRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        while (q.next()) {
            if (!RemoveObject(Series, q.value("SeriesRowID").toLongLong()))
                return false;
        }

        /* remove analyses associated with this subject */
        q.prepare("select AnalysisRowID from Analysis where StudyRowID = :studyRowID");
        q.bindValue(":studyRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        while (q.next()) {
            if (!RemoveObject(Analysis, q.value("AnalysisRowID").toLongLong()))
                return false;
        }

        /* remove files from the archive */
        if (fileMode == FileMode::ExistingPackage) {
            /* same path rules as the writers, including the 'seq' directory formats */
            QString studyArchivePath = GetDataPaths().value(QString("Study:%1").arg(objectRowID));
            QString m;
            if (!RemoveDirectoryFromArchive(studyArchivePath, packagePath, m))
                return false;
        }

        /* remove the study */
        q.prepare("delete from Study where StudyRowID = :studyRowID");
        q.bindValue(":studyRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        return true;
    }
    else if (object == Series) {
        /* remove files from archive. The path is computed from the object, so this must happen before it is deleted from the database */
        if (fileMode == FileMode::ExistingPackage) {
            /* same path rules as the writers, including the 'seq' directory formats */
            QString seriesArchivePath = GetDataPaths().value(QString("Series:%1").arg(objectRowID));
            QString m;
            if (!RemoveDirectoryFromArchive(seriesArchivePath, packagePath, m))
                return false;
        }

        /* delete from database */
        QSqlQuery q(QSqlDatabase::database(databaseUUID));
        q.prepare("delete from Series where SeriesRowID = :seriesRowID");
        q.bindValue(":seriesRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        return true;
    }
    else if (object == Analysis) {
        /* remove files from archive. The path is computed from the object, so this must happen before it is deleted from the database */
        if (fileMode == FileMode::ExistingPackage) {
            /* same path rules as the writers, including the 'seq' directory formats */
            QString analysisArchivePath = GetDataPaths().value(QString("Analysis:%1").arg(objectRowID));
            QString m;
            if (!RemoveDirectoryFromArchive(analysisArchivePath, packagePath, m))
                return false;
        }

        /* delete from database */
        QSqlQuery q(QSqlDatabase::database(databaseUUID));
        q.prepare("delete from Analysis where AnalysisRowID = :analysisRowID");
        q.bindValue(":analysisRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        return true;
    }
    else if (object == Intervention) {
        QSqlQuery q(QSqlDatabase::database(databaseUUID));
        q.prepare("delete from Intervention where InterventionRowID = :InterventionRowID");
        q.bindValue(":InterventionRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        return true;
    }
    else if (object == Observation) {
        QSqlQuery q(QSqlDatabase::database(databaseUUID));
        q.prepare("delete from Observation where ObservationRowID = :observationRowID");
        q.bindValue(":observationRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        return true;
    }
    else if (object == Experiment) {
        /* remove files from archive. The path is computed from the object, so this must happen before it is deleted from the database */
        if (fileMode == FileMode::ExistingPackage) {
            squirrelExperiment sqrlExperiment(databaseUUID);
            sqrlExperiment.SetObjectID(objectRowID);
            sqrlExperiment.Get();
            QString experimentArchivePath = sqrlExperiment.VirtualPath();
            QString m;
            if (!RemoveDirectoryFromArchive(experimentArchivePath, packagePath, m))
                return false;
        }

        /* delete from database */
        QSqlQuery q(QSqlDatabase::database(databaseUUID));
        q.prepare("delete from Experiment where ExperimentRowID = :experimentRowID");
        q.bindValue(":experimentRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        return true;
    }
    else if (object == Pipeline) {
        /* remove files from archive. The path is computed from the object, so this must happen before it is deleted from the database */
        if (fileMode == FileMode::ExistingPackage) {
            squirrelPipeline sqrlPipeline(databaseUUID);
            sqrlPipeline.SetObjectID(objectRowID);
            sqrlPipeline.Get();
            QString pipelineArchivePath = sqrlPipeline.VirtualPath();
            QString m;
            if (!RemoveDirectoryFromArchive(pipelineArchivePath, packagePath, m))
                return false;
        }

        /* delete from database */
        QSqlQuery q(QSqlDatabase::database(databaseUUID));
        q.prepare("delete from Pipeline where PipelineRowID = :pipelineRowID");
        q.bindValue(":pipelineRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        q.prepare("delete from PipelineDataStep where PipelineRowID = :pipelineRowID");
        q.bindValue(":pipelineRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        return true;
    }
    else if (object == GroupAnalysis) {
        /* remove files from archive. The path is computed from the object, so this must happen before it is deleted from the database */
        if (fileMode == FileMode::ExistingPackage) {
            squirrelGroupAnalysis sqrlGroupAnalysis(databaseUUID);
            sqrlGroupAnalysis.SetObjectID(objectRowID);
            sqrlGroupAnalysis.Get();
            QString groupAnalysisArchivePath = sqrlGroupAnalysis.VirtualPath();
            QString m;
            if (!RemoveDirectoryFromArchive(groupAnalysisArchivePath, packagePath, m))
                return false;
        }

        /* delete from database */
        QSqlQuery q(QSqlDatabase::database(databaseUUID));
        q.prepare("delete from GroupAnalysis where GroupAnalysisRowID = :groupAnalysisRowID");
        q.bindValue(":groupAnalysisRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        return true;
    }
    else if (object == DataDictionary) {
        /* remove files from archive. The path is computed from the object, so this must happen before it is deleted from the database */
        if (fileMode == FileMode::ExistingPackage) {
            squirrelDataDictionary sqrlDataDictionary(databaseUUID);
            sqrlDataDictionary.SetObjectID(objectRowID);
            sqrlDataDictionary.Get();
            QString dataDictionaryArchivePath = sqrlDataDictionary.VirtualPath();
            QString m;
            if (!RemoveDirectoryFromArchive(dataDictionaryArchivePath, packagePath, m))
                return false;
        }

        /* delete from database */
        QSqlQuery q(QSqlDatabase::database(databaseUUID));
        q.prepare("delete from DataDictionary where DataDictionaryRowID = :dataDictionaryRowID");
        q.bindValue(":dataDictionaryRowID", objectRowID);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

        return true;
    }
    else {
        Debug("Unknown object type [" + ObjectTypeToString(object) + "]");
        return false;
    }
}

/* ------------------------------------------------------------ */
/* ----- ExtractArchiveFileToMemory --------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Extract a single file from an existing archive and return it as a string
 * @param archivePath Path to the archive
 * @param filePath File path within the archive
 * @param fileContents File contents as a QByteArray
 * @return true if successful, false otherwise
 */
bool squirrel::ExtractArchiveFileToMemory(QString archivePath, QString filePath, QByteArray &fileContents) {
    Debug(QString("Reading file [%1] from archive [%2]...").arg(filePath).arg(archivePath), __FUNCTION__);
    try {
        using namespace bit7z;
        Bit7zLibrary lib(p7zipLibPath.toStdString());
        const bit7z::BitInOutFormat &fmt = archivePath.endsWith(".zip", Qt::CaseInsensitive) ? BitFormat::Zip : BitFormat::SevenZip;
        BitArchiveReader reader(lib, archivePath.toStdString(), fmt);

        /* Locate the item by its exact path and extract it by index. This
           deliberately avoids BitFileExtractor::extractMatching(), which reads
           through the ENTIRE archive (cost proportional to the archive's size, not
           the target file's) - on a multi-GB package that is tens of minutes just
           to pull one small file. Extract-by-index seeks straight to the item. */
        bool found = false;
        uint32_t index = 0;
        for (const auto &item : reader.items()) {
            if (ArchiveItemPath(item.path()) == filePath) {
                index = item.index();
                found = true;
                break;
            }
        }
        if (!found) {
            fileContents = QByteArray();
            Debug(QString("File [%1] not found in archive [%2]").arg(filePath).arg(archivePath), __FUNCTION__);
            return false;
        }

        std::vector<unsigned char> buffer;
        reader.extractTo(buffer, index);
        fileContents = QByteArray(reinterpret_cast<const char*>(buffer.data()), static_cast<int>(buffer.size()));
        Debug(QString("Extracted file [%1]. File is [%2] bytes in length").arg(filePath).arg(fileContents.size()), __FUNCTION__);
        return true;
    }
    catch ( const bit7z::BitException& ex ) {
        /* Do something with ex.what()...*/
        fileContents = QByteArray();
        Debug("Unable to extract file from archive using bit7z library [" + QString(ex.what()) + "]", __FUNCTION__);
        return false;
    }
    catch ( const std::exception& ex ) {
        /* bit7z can let non-bit7z exceptions through - notably std::filesystem_error
           when the process runs out of file descriptors. Catch them here so the
           library returns an error instead of terminating the whole application. */
        fileContents = QByteArray();
        Debug("Unable to extract file from archive [" + QString(ex.what()) + "]", __FUNCTION__);
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- ExtractArchiveFileToMemory --------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Extract a single file from an existing archive and return it as a string
 * @param archivePath Path to the archive
 * @param filePath File path within the archive
 * @param fileContents File contents as a QString
 * @return true if successful, false otherwise
 */
bool squirrel::ExtractArchiveFileToMemory(QString archivePath, QString filePath, QString &fileContents) {
    QByteArray bytes;
    if (!ExtractArchiveFileToMemory(archivePath, filePath, bytes)) {
        fileContents = "Unable to extract file from archive";
        return false;
    }

    fileContents = QString::fromUtf8(bytes);
    return true;
}


/* ------------------------------------------------------------ */
/* ----- CompressDirectoryToArchive --------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Compress an existing directory to a new archive
 * @param dir Directory containing the files to compress
 * @param archivePath Path to the archive
 * @param m Any messages generated during the operation
 * @return true if successful, false otherwise
 */
bool squirrel::CompressDirectoryToArchive(QString dir, QString archivePath, QString &m) {
    Debug(QString("Compressing directory [%1] to archive [%2]...").arg(dir).arg(archivePath));

    ResetProgress();

    try {
        using namespace bit7z;
        Bit7zLibrary lib(p7zipLibPath.toStdString());

        /* Feed bit7z's compression progress into the instance so a parent polling
           GetProgress()/GetLogBuffer() on another thread can watch this long phase.
           archiveTotalBytes is a local captured by reference; both callbacks and
           compressTo() run synchronously within this scope, so the reference stays
           valid. */
        quint64 archiveTotalBytes = 0;
        std::function<void(uint64_t)> totalCb = [&archiveTotalBytes](uint64_t total) {
            archiveTotalBytes = total;
        };
        std::function<bool(uint64_t)> progressCb = [this, &archiveTotalBytes](uint64_t done) {
            if (archiveTotalBytes > 0)
                SetProgress((double)done / (double)archiveTotalBytes * 100.0);
            return true;
        };

        if (overwritePackage) {
            if (QFile::exists(archivePath) && (archivePath != "")) {
                Debug("Overwrite option specified. Deleting existing package [" + archivePath + "]", __FUNCTION__);
                QFile::remove(archivePath);
            }
        }

        if (archivePath.endsWith(".zip", Qt::CaseInsensitive)) {
            BitArchiveWriter archive(lib, BitFormat::Zip);
            archive.setUpdateMode(UpdateMode::Update);
            archive.setCompressionLevel(BitCompressionLevel::Fastest);
            archive.setRetainDirectories(true);
            archive.setProgressCallback(progressCb);
            archive.setTotalCallback(totalCb);
            archive.addFiles(dir.toStdString(), "*", true); // instead of addDirectory
            archive.compressTo(archivePath.toStdString());
        }
        else {
            BitArchiveWriter archive(lib, BitFormat::SevenZip);
            archive.setUpdateMode(UpdateMode::Update);
            archive.setCompressionLevel(BitCompressionLevel::Fastest);
            archive.setRetainDirectories(true);
            archive.setSolidMode(false);
            archive.setProgressCallback(progressCb);
            archive.setTotalCallback(totalCb);
            archive.addFiles(dir.toStdString(), "*", true); // instead of addDirectory
            archive.compressTo(archivePath.toStdString());
        }
        SetProgress(100.0);
        m = "Successfully compressed directory [" + dir + "] to archive [" + archivePath + "]";
        return true;
    }
    catch ( const bit7z::BitException& ex ) {
        /* Do something with ex.what()...*/
        m = "Unable to compress directory into archive using bit7z library. Error [" + QString(ex.what()) + "]";
        return false;
    }
    catch ( const std::exception& ex ) {
        /* bit7z's addFiles() walks the directory with a std::filesystem
           recursive_directory_iterator, which throws std::filesystem_error (not a
           bit7z::BitException) when the process is out of file descriptors. Catch
           it here so a package write fails cleanly instead of terminating the
           whole application. */
        m = "Unable to compress directory into archive [" + QString(ex.what()) + "]";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- AddFilesToArchive ------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Add/update files to an existing archive
 * @param filePaths File paths to add
 * @param compressedFilePaths Paths to the file paths within the archive
 * @param archivePath Path to the archive
 * @param m Any messages generated during the operation
 * @return true if successful, false otherwise
 */
bool squirrel::AddFilesToArchive(QStringList filePaths, QStringList compressedFilePaths, QString archivePath, QString &m) {
    ResetProgress();

    try {
        using namespace bit7z;
        Bit7zLibrary lib(p7zipLibPath.toStdString());

        /* route bit7z progress into the instance (see CompressDirectoryToArchive) */
        quint64 archiveTotalBytes = 0;
        std::function<void(uint64_t)> totalCb = [&archiveTotalBytes](uint64_t total) {
            archiveTotalBytes = total;
        };
        std::function<bool(uint64_t)> progressCb = [this, &archiveTotalBytes](uint64_t done) {
            if (archiveTotalBytes > 0)
                SetProgress((double)done / (double)archiveTotalBytes * 100.0);
            return true;
        };

        if (archivePath.endsWith(".zip", Qt::CaseInsensitive)) {
            bit7z::BitArchiveEditor editor(lib, archivePath.toStdString(), bit7z::BitFormat::Zip);
            editor.setUpdateMode(UpdateMode::Update);
            editor.setProgressCallback(progressCb);
            editor.setTotalCallback(totalCb);
            for (int i=0; i<filePaths.size(); i++) {
                std::string filePath = filePaths.at(i).toStdString();
                std::string compressedPath = compressedFilePaths.at(i).toStdString();
                editor.addFile(filePath, compressedPath);
            }
            editor.applyChanges();
        }
        else {
            bit7z::BitArchiveEditor editor(lib, archivePath.toStdString(), bit7z::BitFormat::SevenZip);
            editor.setUpdateMode(UpdateMode::Update);
            editor.setSolidMode(false);
            editor.setProgressCallback(progressCb);
            editor.setTotalCallback(totalCb);
            for (int i=0; i<filePaths.size(); i++) {
                std::string filePath = filePaths.at(i).toStdString();
                std::string compressedPath = compressedFilePaths.at(i).toStdString();
                editor.addFile(filePath, compressedPath);
            }
            editor.applyChanges();
        }
        SetProgress(100.0);
        m = "Successfully added/updated file(s) to archive [" + archivePath + "]";
        return true;
    }
    catch ( const bit7z::BitException& ex ) {
        /* Do something with ex.what()...*/
        m = "Unable to add/update files into archive using bit7z library [" + QString(ex.what()) + "]";
        return false;
    }
    catch ( const std::exception& ex ) {
        /* catch std::filesystem_error etc. (e.g. out of file descriptors) so the
           library returns an error instead of terminating the application */
        m = "Unable to add/update files into archive [" + QString(ex.what()) + "]";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- RemoveDirectoryFromArchive --------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Recursively remove a directory from an archive
 * @param compressedDirPath The path to delete
 * @param archivePath Path to the archive
 * @param m Any messages generated during he operation
 * @return true if successful, false otherwise
 */
bool squirrel::RemoveDirectoryFromArchive(QString compressedDirPath, QString archivePath, QString &m) {
    try {
        using namespace bit7z;
        Bit7zLibrary lib(p7zipLibPath.toStdString());

        if (archivePath.endsWith(".zip", Qt::CaseInsensitive)) {
            /* first, get the index of the directory to remove */
            std::vector<uint32_t> indexes;
            BitArchiveReader reader(lib, archivePath.toStdString(), bit7z::BitFormat::Zip);
            for (const auto& item : reader) {
                QString archivedPath = ArchiveItemPath(item.path());
                /* match the directory itself, or anything inside it. A bare prefix match
                   would also remove e.g. data/S10 when removing data/S1 */
                if ((archivedPath == compressedDirPath) || archivedPath.startsWith(compressedDirPath + "/")) {
                    indexes.push_back(item.index());
                }
            }

            /* next, remove the item from the archive and apply changes */
            bit7z::BitArchiveEditor editor(lib, archivePath.toStdString(), bit7z::BitFormat::Zip);
            editor.setUpdateMode(UpdateMode::Update);
            for (uint32_t index : indexes) {
                editor.deleteItem(index);
            }
            editor.applyChanges();
        }
        else {
            /* first, get the index of the directory to remove */
            std::vector<uint32_t> indexes;
            BitArchiveReader reader(lib, archivePath.toStdString(), bit7z::BitFormat::SevenZip);
            for (const auto& item : reader) {
                QString archivedPath = ArchiveItemPath(item.path());
                /* match the directory itself, or anything inside it. A bare prefix match
                   would also remove e.g. data/S10 when removing data/S1 */
                if ((archivedPath == compressedDirPath) || archivedPath.startsWith(compressedDirPath + "/")) {
                    indexes.push_back(item.index());
                }
            }

            /* next, remove the item from the archive and apply changes */
            bit7z::BitArchiveEditor editor(lib, archivePath.toStdString(), bit7z::BitFormat::SevenZip);
            editor.setUpdateMode(UpdateMode::Update);
            for (uint32_t index : indexes) {
                editor.deleteItem(index);
            }
            editor.applyChanges();
        }
        m = "Successfully removed file(s) from archive [" + archivePath + "]";
        return true;
    }
    catch ( const bit7z::BitException& ex ) {
        /* Do something with ex.what()...*/
        m = "Unable to remove files from archive using bit7z library [" + QString(ex.what()) + "]";
        return false;
    }
    catch ( const std::exception& ex ) {
        /* catch std::filesystem_error etc. (e.g. out of file descriptors) so the
           library returns an error instead of terminating the application */
        m = "Unable to remove files from archive [" + QString(ex.what()) + "]";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- RenameDirectoriesInArchive --------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Rename (move) directories within an archive, in a single edit of the archive
 * @param renames list of (old directory, new directory) pairs, without trailing slashes
 * @param archivePath Path to the archive
 * @param m Any messages generated during the operation
 * @return true if successful, false otherwise
 *
 * Every item is renamed by its index in the original archive, so the renames can
 * overlap or swap (A->B and B->A) without colliding. If an item is inside more
 * than one of the old directories, the longest (deepest) match is used.
 */
bool squirrel::RenameDirectoriesInArchive(QList<QStringPair> renames, QString archivePath, QString &m) {
    if (renames.isEmpty())
        return true;

    try {
        using namespace bit7z;
        Bit7zLibrary lib(p7zipLibPath.toStdString());
        const BitInOutFormat &fmt = archivePath.endsWith(".zip", Qt::CaseInsensitive) ? static_cast<const BitInOutFormat&>(BitFormat::Zip) : static_cast<const BitInOutFormat&>(BitFormat::SevenZip);

        /* find the new path of every item inside a renamed directory */
        QList<QPair<uint32_t, QString>> itemRenames;
        BitArchiveReader reader(lib, archivePath.toStdString(), fmt);
        for (const auto& item : reader) {
            QString archivedPath = ArchiveItemPath(item.path());
            int bestLength = -1;
            QString newPath;
            for (const QStringPair &r : renames) {
                if (((archivedPath == r.first) || archivedPath.startsWith(r.first + "/")) && (r.first.length() > bestLength)) {
                    bestLength = r.first.length();
                    newPath = r.second + archivedPath.mid(r.first.length());
                }
            }
            if (bestLength >= 0)
                itemRenames.append(qMakePair(item.index(), newPath));
        }

        if (itemRenames.isEmpty()) {
            m = "No archive items to rename";
            return true;
        }

        BitArchiveEditor editor(lib, archivePath.toStdString(), fmt);
        editor.setUpdateMode(UpdateMode::Update);
        for (const auto &ir : itemRenames)
            editor.renameItem(ir.first, ir.second.toStdString());
        editor.applyChanges();

        m = QString("Moved [%1] archive item(s) in [%2]").arg(itemRenames.size()).arg(archivePath);
        return true;
    }
    catch ( const bit7z::BitException& ex ) {
        m = "Unable to rename files in archive using bit7z library [" + QString(ex.what()) + "]";
        return false;
    }
    catch ( const std::exception& ex ) {
        m = "Unable to rename files in archive [" + QString(ex.what()) + "]";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- GetDataPaths ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get the archive directory of every subject, study, series, analysis, experiment, pipeline, group analysis, and data dictionary
 * @return hash of 'ObjectType:RowID' to the object's directory within the package
 *
 * The paths follow the same rules as the objects' VirtualPath() functions, but are
 * built from a few queries so this is fast on packages with many series.
 */
QHash<QString, QString> squirrel::GetDataPaths() {
    QHash<QString, QString> paths;
    QHash<qint64, QString> subjectDirs;
    QHash<qint64, QString> studyDirs;
    QSqlQuery q(QSqlDatabase::database(databaseUUID));

    q.prepare("select SubjectRowID, ID, SequenceNumber from Subject");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        qint64 rowID = q.value("SubjectRowID").toLongLong();
        QString dir = (SubjectDirFormat == "orig") ? utils::CleanString(q.value("ID").toString()) : QString::number(q.value("SequenceNumber").toInt());
        subjectDirs[rowID] = "data/" + dir;
        paths[QString("Subject:%1").arg(rowID)] = subjectDirs[rowID];
    }

    q.prepare("select StudyRowID, SubjectRowID, StudyNumber, SequenceNumber from Study");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        qint64 rowID = q.value("StudyRowID").toLongLong();
        QString dir = (StudyDirFormat == "orig") ? QString::number(q.value("StudyNumber").toInt()) : QString::number(q.value("SequenceNumber").toInt());
        studyDirs[rowID] = subjectDirs.value(q.value("SubjectRowID").toLongLong()) + "/" + dir;
        paths[QString("Study:%1").arg(rowID)] = studyDirs[rowID];
    }

    q.prepare("select SeriesRowID, StudyRowID, SeriesNumber, SequenceNumber from Series");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        QString dir = (SeriesDirFormat == "orig") ? QString::number(q.value("SeriesNumber").toLongLong()) : QString::number(q.value("SequenceNumber").toInt());
        paths[QString("Series:%1").arg(q.value("SeriesRowID").toLongLong())] = studyDirs.value(q.value("StudyRowID").toLongLong()) + "/" + dir;
    }

    q.prepare("select a.AnalysisRowID, a.StudyRowID, b.PipelineName from Analysis a left join Pipeline b on a.PipelineRowID = b.PipelineRowID");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next()) {
        QString pipelineName = q.value("PipelineName").toString();
        if (pipelineName != "")
            paths[QString("Analysis:%1").arg(q.value("AnalysisRowID").toLongLong())] = studyDirs.value(q.value("StudyRowID").toLongLong()) + "/" + pipelineName;
    }

    /* package-level objects, which are stored by name */
    q.prepare("select ExperimentRowID, ExperimentName from Experiment");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next())
        paths[QString("Experiment:%1").arg(q.value(0).toLongLong())] = "experiments/" + utils::CleanString(q.value(1).toString());

    q.prepare("select PipelineRowID, PipelineName from Pipeline");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next())
        paths[QString("Pipeline:%1").arg(q.value(0).toLongLong())] = "pipelines/" + q.value(1).toString();

    q.prepare("select GroupAnalysisRowID, GroupAnalysisName from GroupAnalysis");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next())
        paths[QString("GroupAnalysis:%1").arg(q.value(0).toLongLong())] = "group-analysis/" + utils::CleanString(q.value(1).toString());

    q.prepare("select DataDictionaryRowID, DataDictionaryName from DataDictionary");
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    while (q.next())
        paths[QString("DataDictionary:%1").arg(q.value(0).toLongLong())] = "data-dictionary/" + utils::CleanString(q.value(1).toString());

    return paths;
}


/* ------------------------------------------------------------ */
/* ----- MoveDataPaths ---------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Move data files in the archive to match the objects' current directories
 * @param before the directories from GetDataPaths(), taken before the change
 * @param m Any messages generated during the operation
 * @return true if successful (or nothing needed to move), false otherwise
 *
 * Changing a subject ID, study number, or series number, or resequencing objects
 * when a directory format is 'seq', changes where an object's files should be.
 * Only squirrel.json is rewritten by the writers, so the files are moved here.
 */
bool squirrel::MoveDataPaths(const QHash<QString, QString> &before, QString &m) {
    if (fileMode != ExistingPackage)
        return true;

    QHash<QString, QString> after = GetDataPaths();
    QList<QStringPair> renames;
    for (auto it = before.constBegin(); it != before.constEnd(); ++it) {
        if (after.contains(it.key()) && (after.value(it.key()) != it.value())) {
            renames.append(QStringPair(it.value(), after.value(it.key())));
            Log(QString("Moving [%1] to [%2]").arg(it.value()).arg(after.value(it.key())));
        }
    }

    if (renames.isEmpty())
        return true;

    bool ok = RenameDirectoriesInArchive(renames, GetPackagePath(), m);
    Log(m);
    return ok;
}


/* ------------------------------------------------------------ */
/* ----- UpdateMemoryFileToArchive ---------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Update a single file, from memory, into an existing archive
 * @param file File contents as a QString
 * @param compressedFilePath File path within the archive
 * @param archivePath Path to the archive
 * @param m Any messages generated during the operation
 * @return true if successful, false otherwise
 */
bool squirrel::UpdateMemoryFileToArchive(QString file, QString compressedFilePath, QString archivePath, QString &m) {
    try {
        using namespace bit7z;
        Bit7zLibrary lib(p7zipLibPath.toStdString());
        /* convert the QString to a istream */
        std::istringstream i(file.toStdString());

        if (archivePath.endsWith(".zip", Qt::CaseInsensitive)) {
            bit7z::BitArchiveEditor editor(lib, archivePath.toStdString(), bit7z::BitFormat::Zip);
            editor.setUpdateMode(UpdateMode::Update);
            editor.setProgressCallback(progressCallback);
            editor.setTotalCallback(totalArchiveSizeCallback);
            editor.updateItem(compressedFilePath.toStdString(), i);
            editor.applyChanges();
        }
        else {
            bit7z::BitArchiveEditor editor(lib, archivePath.toStdString(), bit7z::BitFormat::SevenZip);
            editor.setUpdateMode(UpdateMode::Update);
            editor.setSolidMode(false);
            editor.setProgressCallback(progressCallback);
            editor.setTotalCallback(totalArchiveSizeCallback);
            editor.updateItem(compressedFilePath.toStdString(), i);
            editor.applyChanges();
        }
        m = "Successfully compressed memory file to archive [" + archivePath + "]";
        return true;
    }
    catch ( const bit7z::BitException& ex ) {
        /* Do something with ex.what()...*/
        m = "Unable to compress directory into archive using bit7z library [" + QString(ex.what()) + "]";
        return false;
    }
    catch ( const std::exception& ex ) {
        /* catch std::filesystem_error etc. (e.g. out of file descriptors) so the
           library returns an error instead of terminating the application */
        m = "Unable to compress directory into archive [" + QString(ex.what()) + "]";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- ExtractArchiveToDirectory ---------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Extract an entire archive to a specified directory
 * @param archivePath Path to the archive
 * @return true if successful, false otherwise
 */
bool squirrel::ExtractArchiveToDirectory(QString archivePath, QString destinationPath, QString &m) {

    Log(QString("Extracting %1 to %2").arg(archivePath).arg(destinationPath));

    if (!QFile::exists(archivePath)) {
        m = "Unable to extract archive [" + archivePath + "] because it does not exist";
        return false;
    }

    try {
        using namespace bit7z;
        Bit7zLibrary lib(p7zipLibPath.toStdString());

        /* the extractor creates the destination if it is missing, but do it here so a
           failure to create it is reported before any extraction starts */
        if (!QDir().mkpath(destinationPath)) {
            m = "Unable to create destination directory [" + destinationPath + "]";
            return false;
        }

        const BitInFormat &format = archivePath.endsWith(".zip", Qt::CaseInsensitive) ? BitFormat::Zip : BitFormat::SevenZip;
        BitFileExtractor extractor(lib, format);
        extractor.setProgressCallback(progressCallback);
        extractor.setTotalCallback(totalArchiveSizeCallback);
        extractor.extract(archivePath.toStdString(), destinationPath.toStdString());

        m = "Successfully extracted archive [" + archivePath + "] to directory [" + destinationPath + "]";
        return true;
    }
    catch ( const bit7z::BitException& ex ) {
        m = "Unable to extract archive to directory using bit7z library [" + QString(ex.what()) + "]";
        return false;
    }
    catch ( const std::exception& ex ) {
        /* catch std::filesystem_error etc. so the library returns an error instead of
           terminating the application */
        m = "Unable to extract archive to directory [" + QString(ex.what()) + "]";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- SeriesDirOfArchivePath ------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Return the series directory (data/<subject>/<study>/<series>) of an archive path
 * @param path an archive entry path, e.g. "data/S001/1/2/params.json"
 * @return the first four path components, or "" if the path has fewer than four
 */
static QString SeriesDirOfArchivePath(const QString &path) {
    int slashes = 0;
    for (int i = 0; i < path.size(); i++) {
        if (path.at(i) == '/') {
            if (++slashes == 4)
                return path.left(i);
        }
    }
    return QString();
}


/* ------------------------------------------------------------ */
/* ----- PreloadArchiveForRead -------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Open the package archive once and cache everything Read() needs per series
 * @param paramsByPath filled with the contents of every params.json, keyed by archive path
 * @param filesBySeriesDir filled with the files under each series directory
 *        (data/<subject>/<study>/<series>), keyed by that directory
 * @param m output message on failure
 * @return true if successful
 *
 * For every series, Read() needs that series' params.json and the list of files
 * under its directory. Fetching those per series re-opens the archive each time,
 * and opening a 7z parses metadata for every entry - O(entries) per open - so a
 * package with N series costs O(N^2) and a large package can take tens of minutes.
 * This opens the archive a SINGLE time and gathers all of it in one pass, so the
 * per-series work in Read() becomes hash lookups.
 */
bool squirrel::PreloadArchiveForRead(QHash<QString, QByteArray> &paramsByPath, QHash<QString, QStringList> &filesBySeriesDir, QString &m) {
    try {
        using namespace bit7z;
        Bit7zLibrary lib(p7zipLibPath.toStdString());
        const bit7z::BitInOutFormat &fmt = GetPackagePath().endsWith(".zip", Qt::CaseInsensitive) ? BitFormat::Zip : BitFormat::SevenZip;
        BitArchiveReader reader(lib, GetPackagePath().toStdString(), fmt);

        /* one metadata pass: group files by series dir, and note the params.json indices */
        QList<QPair<QString, quint32>> paramItems;
        for (const auto &item : reader) {
            if (item.isDir())
                continue;
            QString path = ArchiveItemPath(item.path());

            QString seriesDir = SeriesDirOfArchivePath(path);
            if (!seriesDir.isEmpty())
                filesBySeriesDir[seriesDir].append(path);

            if (path.endsWith("/params.json"))
                paramItems.append(qMakePair(path, item.index()));
        }

        /* extract every params.json from the same open reader, by index */
        for (const auto &pi : paramItems) {
            std::vector<unsigned char> buffer;
            reader.extractTo(buffer, pi.second);
            paramsByPath[pi.first] = QByteArray(reinterpret_cast<const char*>(buffer.data()), static_cast<int>(buffer.size()));
        }
        return true;
    }
    catch ( const bit7z::BitException& ex ) {
        m = "Unable to preload archive for reading using bit7z library [" + QString(ex.what()) + "]";
        return false;
    }
    catch ( const std::exception& ex ) {
        m = "Unable to preload archive for reading [" + QString(ex.what()) + "]";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- GetArchiveFileListing -------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get a list of files within an archive that are under a given sub-directory
 * @param archivePath path to the archive file (.zip or .7z)
 * @param subDir path prefix to filter archive entries
 * @param files output list of matching archive entry paths
 * @param m output message on failure
 * @return true if successful
 */
bool squirrel::GetArchiveFileListing(QString archivePath, QString subDir, QStringList &files, QString &m) {
    /* archive paths use '/' (see ArchiveItemPath); accept a prefix written with '\' too */
    subDir.replace('\\', '/');
    try {
        using namespace bit7z;
        Bit7zLibrary lib(p7zipLibPath.toStdString());
        const BitInOutFormat &fmt = archivePath.endsWith(".zip", Qt::CaseInsensitive) ? static_cast<const BitInOutFormat&>(BitFormat::Zip) : static_cast<const BitInOutFormat&>(BitFormat::SevenZip);

        BitArchiveReader reader(lib, archivePath.toStdString(), fmt);
        for (const auto& item : reader) {
            QString archivedPath = ArchiveItemPath(item.path());
            if (archivedPath.startsWith(subDir))
                files.append(archivedPath);
        }
        return true;
    }
    catch ( const bit7z::BitException& ex ) {
        /* Do something with ex.what()...*/
        m = "Unable to get subdirectory listing using bit7z library [" + QString(ex.what()) + "]";
        return false;
    }
    catch ( const std::exception& ex ) {
        /* catch std::filesystem_error etc. (e.g. out of file descriptors) so the
           library returns an error instead of terminating the application */
        m = "Unable to get subdirectory listing [" + QString(ex.what()) + "]";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- SetDebugSQL ------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief Set the option to print SQL debugging statements
 * @param d `true` to print debug statements, `false` otherwise
 */
void squirrel::SetDebugSQL(bool d) {
    debugSQL = d;

    if (debugSQL)
        Log("DebugSQL set to ON");
    else
        Log("DebugSQL set to OFF");
}


/* ------------------------------------------------------------ */
/* ----- SetDebug --------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Set the option to print debugging information
 * @param d `true` to print debug information, `false` otherwise
 */
void squirrel::SetDebug(bool d) {
    debug = d;

    if (debug)
        Log("Debug set to ON");
    else
        Log("Debug set to OFF");
}


/* ------------------------------------------------------------ */
/* ----- SetOverwritePackage ---------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Set the option to overwrite an existing package
 * @param o `true` to overwrite an existing package, `false` otherwise
 */
void squirrel::SetOverwritePackage(bool o) {
    overwritePackage = o;

    if (overwritePackage)
        Log("OverwritePackage set to ON");
    else
        Log("OverwritePackage set to OFF");
}


/* ------------------------------------------------------------ */
/* ----- SetQuickRead ----------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Set the option to do a quick read (*not* reading the params.json files) or not
 * @param q `true` to perform a quick read, `false` otherwise
 */
void squirrel::SetQuickRead(bool q) {
    quickRead = q;

    if (quickRead)
        Log("QuickRead set to ON (params.json files will NOT be read)");
    else
        Log("QuickRead set to OFF (params.json files will be read)");
}


/* ------------------------------------------------------------ */
/* ----- SetSystemTempDir ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Allow a different temp directory to be used. Sometimes /tmp
 * is on a small partition, and creating a squirrel file of several hundred
 * GB may fill up the root partition
 * @param tmpdir The system temp directory to use
 */
void squirrel::SetSystemTempDir(QString tmpdir) {
    tmpdir = tmpdir.trimmed();

    if (tmpdir == "") {
        systemTempDir = QDir::tempPath();
        Log("Specified systemTempDir is blank, using default of " + QDir::tempPath());
    }
    else {
        if (QFile::exists(tmpdir)) {
            systemTempDir = tmpdir;
            Log("Using systemTempDir [" + tmpdir + "]");
        }
        else {
            systemTempDir = QDir::tempPath();
            Log("Specified systemTempDir [" + tmpdir + "] does not exist, using default of " + QDir::tempPath());
        }
    }
}


/* ------------------------------------------------------------ */
/* ----- GetSystemTempDir ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get the previously specified system temp dir [using SetSystemTempDir()], or the default temp dir if blank
 * @return the temp dir
 */
QString squirrel::GetSystemTempDir() {

    if (systemTempDir == "")
        return QDir::tempPath();
    else
        return systemTempDir;
}


/* ------------------------------------------------------------ */
/* ----- GetJsonHeader ---------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get the contents of the JSON header
 * @param jdoc a QJsonDocument object containing the header
 * @return `true` if successful, `false` otherwise
 */
bool squirrel::GetJsonHeader(QJsonDocument &jdoc) {

    QByteArray jsonbytes;
    if (!ExtractArchiveFileToMemory(GetPackagePath(), "squirrel.json", jsonbytes)) {
        Log("Error reading squirrel package. Unable to find squirrel.json");
        utils::Print("Error reading squirrel package. Unable to find squirrel.json");
        return false;
    }
    else {
        Log(QString("Extracted package header [%1]").arg(utils::HumanReadableSize(jsonbytes.size())));
    }

    jdoc = QJsonDocument::fromJson(jsonbytes);
    return true;
}


/* ------------------------------------------------------------ */
/* ----- UpdateJsonHeader ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Update the JSON package header
 * @param json QString with the contents of the entire JSON formatted file to be written
 * @return `true` if successful, `false` otherwise
 */
bool squirrel::UpdateJsonHeader(QString json) {
    QString m;
    if (!UpdateMemoryFileToArchive(json, "squirrel.json", GetPackagePath(), m)) {
        Log("Error [" + m + "] compressing memory file to archive");
        return false;
    }

    return true;
}


/* ------------------------------------------------------------ */
/* ----- ExtractArchiveFilesToDirectory ----------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Extract files matching a pattern from an archive to a directory
 * @param archivePath path to the archive file (.zip or .7z)
 * @param filePattern glob pattern to match archive entries (e.g. "data/S1234/1/2/ *")
 * @param outDir directory to extract matching files into
 * @param m output message describing success or failure
 * @return true if successful
 */
bool squirrel::ExtractArchiveFilesToDirectory(QString archivePath, QString filePattern, QString outDir, QString &m) {
    /* bit7z matches the pattern against the native item path (see NativeArchivePattern) */
    filePattern = NativeArchivePattern(filePattern);
    Log(QString("Attempting to extract files [%1] from archive [%2] to path [%3]").arg(filePattern).arg(archivePath).arg(outDir));
    try {
        using namespace bit7z;
        Bit7zLibrary lib(p7zipLibPath.toStdString());
        if (archivePath.endsWith(".zip", Qt::CaseInsensitive)) {
            BitFileExtractor extractor(lib, BitFormat::Zip);
            //extractor.setProgressCallback(progressCallback);
            //extractor.setTotalCallback(totalArchiveSizeCallback);
            Debug(QString("Attempting to extract files [%1] from archive [%2] to path [%3]").arg(filePattern).arg(archivePath).arg(outDir));
            extractor.extractMatching(archivePath.toStdString(), filePattern.toStdString(), outDir.toStdString());
        }
        else {
            BitFileExtractor extractor(lib, BitFormat::SevenZip);
            //extractor.setProgressCallback(progressCallback);
            //extractor.setTotalCallback(totalArchiveSizeCallback);
            Debug(QString("Attempting to extract files [%1] from archive [%2] to path [%3]").arg(filePattern).arg(archivePath).arg(outDir));
            extractor.extractMatching(archivePath.toStdString(), filePattern.toStdString(), outDir.toStdString());
        }
        m = QString("Extracted files [%1] from archive [%2] to directory [%3]...").arg(filePattern).arg(archivePath).arg(outDir);
        return true;
    }
    catch ( const bit7z::BitException& ex ) {
        /* Do something with ex.what()...*/
        m = "Unable to extract files from archive using bit7z library [" + QString(ex.what()) + "]";
        return false;
    }
    catch ( const std::exception& ex ) {
        /* catch std::filesystem_error etc. (e.g. out of file descriptors) so the
           library returns an error instead of terminating the application */
        m = "Unable to extract files from archive [" + QString(ex.what()) + "]";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- GetFreeDiskSpace ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Gets the free disk space where the current package lives on disk
 * @return disk free space in bytes
 */
qint64 squirrel::GetFreeDiskSpace() {
    QStorageInfo storage = QStorageInfo::root();
    storage.setPath(GetSystemTempDir());

    if (storage.isReadOnly())
        return 0;
    else
        return storage.bytesAvailable();
}


/* ------------------------------------------------------------ */
/* ----- ObjectTypeToString ----------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get the string object type from an enum
 * @param object enum representation of the object type
 * @return the `QString` object type
 */
QString squirrel::ObjectTypeToString(ObjectType object) {
    switch (object) {
        case Analysis: return "Analysis"; break;
        case BehSeries: return "BehSeries"; break;
        case DataDictionary: return "DataDictionary"; break;
        case DataDictionaryItem: return "DataDictionaryItem"; break;
        case DataStep: return "DataStep"; break;
        case Experiment: return "Experiment"; break;
        case GroupAnalysis: return "GroupAnalysis"; break;
        case Intervention: return "Intervention"; break;
        case Observation: return "Observation"; break;
        case Package: return "Package"; break;
        case Params: return "Params"; break;
        case Pipeline: return "Pipeline"; break;
        case Series: return "Series"; break;
        case Study: return "Study"; break;
        case Subject: return "Subject"; break;
        default: return "UnknownObjectType";
    }
}


/* ------------------------------------------------------------ */
/* ----- ObjectTypeToEnum ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Get the enum object type from a string
 * @param object QString representation of the object type
 * @return the `enum` object type
 */
ObjectType squirrel::ObjectTypeToEnum(QString object) {
    object.replace("-", "");
    if (object.toLower() == "package") { return Package; }
    if (object.toLower() == "params") { return Params; }
    if (object.toLower() == "analysis") { return Analysis; }
    if (object.toLower() == "behseries") { return BehSeries; }
    if (object.toLower() == "datadictionary") { return DataDictionary; }
    if (object.toLower() == "datadictionaryitem") { return DataDictionaryItem; }
    if (object.toLower() == "datastep") { return DataStep; }
    if (object.toLower() == "experiment") { return Experiment; }
    if (object.toLower() == "groupanalysis") { return GroupAnalysis; }
    if (object.toLower() == "intervention") { return Intervention; }
    if (object.toLower() == "observation") { return Observation; }
    if (object.toLower() == "pipeline") { return Pipeline; }
    if (object.toLower() == "series") { return Series; }
    if (object.toLower() == "study") { return Study; }
    if (object.toLower() == "subject") { return Subject; }

    return UnknownObjectType;
}
