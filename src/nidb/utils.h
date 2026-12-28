/* ------------------------------------------------------------------------------
  NIDB utils.h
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

#ifndef UTILS_H
#define UTILS_H

#include <QString>
#include <QFile>
#include <QDir>
#include <QImage>
#include <QList>
#include <QHash>
#include <QDate>
#include <QProcess>
#include <QDirIterator>
#include <QCryptographicHash>
#include <QRandomGenerator>
#include <QCollator>
#include <QRegularExpression>
#include <QCoreApplication>
#include <QJsonObject>
#include <QJsonArray>
#include <QJsonDocument>
#include <QStandardPaths>
#ifdef Q_OS_UNIX
#  include <sys/stat.h>
#  include <unistd.h>
#endif

typedef QHash <int, QHash<QString, QString> > indexedHash;
static const QRegularExpression REwhiteSpace("\\s*");
static const QRegularExpression REnonAlphaNum("[^a-zA-Z0-9_-]");

struct BIDSMapping {
    QString bidsEntity;
    QString bidsIntendedForEntity;
    QString bidsIntendedForFileExtension;
    QString bidsIntendedForRun;
    QString bidsIntendedForSuffix;
    QString bidsIntendedForTask;
    QString bidsPEDirection;
    QString bidsSuffix;
    QString bidsTask;
    QString imageType;
    QString phaseDir;
    QString protocol;
    bool bidsAutoNumberRuns;
    bool bidsIncludeAcquisition;
    int bidsRun;
    int run;

    QString mappingMessage;
    bool isValid;
};

struct UploadOptions {
    QDateTime uploadStartDate;
    QDateTime uploadEndDate;
    QString status;
    double statusPercent;
    QString log;
    QString originalFileList;
    QString source;
    QString type;
    QString dataPath;
    QString stagingPath;
    int projectRowID;
    QString patientID;
    QString modality;
    bool guessModality;
    QString subjectMatchCriteria;
    QString studyMatchCriteria;
    QString seriesMatchCriteria;
    bool isValid;
};

struct computeCluster {
    QString name;
    QString description;
    QString type;
    QString submitHostname;
    QString submitHostUsername;
    QString clusterUsername;
    QString queue;
    qint64 maxWallTime = -1;
    qint64 memory = 1;
    qint64 numCores = 1;
};

enum class ExportFormat { Original, Dicom, DicomLite, DicomFull, Nifti4dgz, Nifti4d, Nifti3dgz, Nifti3d, NiftiMe, BIDS, Squirrel };
enum StorageType { NFS, S3, GCS };

/* generic functions */
QList<double> SplitStringArrayToDouble(QStringList a);
QList<int> SplitStringArrayToInt(QStringList a);
QList<int> SplitStringToIntArray(QString a);
QString CreateCurrentDateTime(int format=1);
QString CreateLogDate();
QString GenerateRandomString(int n);
QString JoinIntArray(QList<int> a, QString glue);
QString ParseDate(QString s);
QString ParseTime(QString s);
QString RemoveNonAlphaNumericChars(QString s);
QString SystemCommand(QString s, bool detail=true, bool truncate=false);
QString WrapText(QString s, int col);
QString ShellQuote(QString s);
QStringList ShellWords(QString s);
bool IsDouble(QString s);
bool IsInt(QString s);
bool IsNumber(QString s);
bool ParseCSV(QString csv, indexedHash &table, QStringList &columns, QString &msg);
bool SandboxedSystemCommand(QString s, QString dir, QString &output, QString timeout="00:05:00", bool detail=true, bool truncate=false);
void AppendCustomLog(QString f, QString msg);
void Print(QString s, bool n=true, bool pad=false);
void SortQStringListNaturally(QStringList &s);
QString extractBracketContent(const QString &input);
QString extractAfterBracket(const QString &input);
void flattenJSON(const QJsonObject &obj, QMap<QString, QString> &result, const QString &prefix = "");
bool ResizeImageFile(const QString &imagePath, int maxDimension = 750);

double GetPatientAge(QString PatientAgeStr, QString StudyDate, QString PatientBirthDate);

/* math */
double Mean(QList<double> a);
double Variance(QList<double> a);
double StdDev(QList<double> a);

/* file and directory operations */
QByteArray GetFileChecksum(const QString &fileName, QCryptographicHash::Algorithm hashAlgorithm);
QString UnzipDirectory(QString dir, bool recurse=false);
QStringList FindAllDirs(QString dir, QString pattern, bool recursive=false, bool includepath=false);
QStringList FindAllFiles(QString dir, QString pattern, bool recursive=false);
QStringList ReadTextFileIntoArray(QString filepath, bool ignoreEmptyLines=true);
QString ReadTextFileIntoString(QString filepath);
bool BatchRenameBIDSFiles(QString dir, QString bidsSubject, QString bidsSession, BIDSMapping mapping, int &numfilesrenamed, QString &msg);
bool RenameBIDSSubjectSession(QString dir, QString bidsSubject, QString bidsSession, int &numfilesrenamed, QString &msg);
bool BatchRenameFiles(QString dir, QString seriesnum, QString studynum, QString uid, int &numfilesrenamed, QString &msg);
bool DirectoryExists(QString dir);
bool FileDirectoryExists(QString f);
bool FileExists(QString f);
bool NiDBFindFirstFile(QString dir, QString pattern, QString &f, QString &msg, bool recursive=false);
bool GetZipFileDetails(QString zippath, qint64 &unzipsize, qint64 &zipsize, QString &compression, qint64 &numfiles, QString &filelisting);
bool MakePath(QString p, QString &msg, bool perm777=true);
bool MoveAllFiles(QString indir, QString pattern, QString outdir, QString &msg);
bool NiDBCopyFile(QString f, QString dir, QString &m);
bool NiDBMoveFile(QString f, QString dir, QString &m);
bool RenameFile(QString filepathorig, QString filepathnew, bool force=true);
bool WriteTextFile(QString filepath, QString str, bool append=true);
bool chmod(QString f, QString perm);
bool isExecutableInstalled(const QString &executableName);
void GetDirSizeAndFileCount(QString dir, qint64 &c, qint64 &b, bool recurse=false);
bool CleanPath(const QString &path, int days, qint64 &numFiles, qint64 &numBytes, QString &m, const QString &nameRegex="");
bool SafeDeletePath(const QString &path, const QString &allowedRoot, QString &m);
bool SafeDeletePath(const QString &dir, const QString &allowedRoot, const QString &glob, QString &m);
QString GetDirectoryListing(const QString &path, bool showHidden = false);

/* imaging */
QHash<QString, QString> NiftiInfo(QString niftipath, QString fslprefix="");

#endif // UTILS_H
