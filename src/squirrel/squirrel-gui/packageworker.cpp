/* ------------------------------------------------------------------------------
  squirrel-gui packageworker.cpp
  ------------------------------------------------------------------------------ */

#include "packageworker.h"

#include <QDir>
#include <QDirIterator>
#include <QFileInfo>
#include <QMutexLocker>

#include "dicomslice.h"
#include "modify.h"
#include "squirrel.h"

PackageWorker::PackageWorker(QObject *parent) : QObject(parent) {}

PackageWorker::~PackageWorker() {
    QMutexLocker lock(&sqrlMutex);
    sqrl.reset();
}

/* ------------------------------------------------------------ */
QString PackageWorker::DrainLog() {
    QMutexLocker lock(&sqrlMutex);
    if (!sqrl)
        return QString();
    return sqrl->GetLogBuffer();
}

/* ------------------------------------------------------------ */
void PackageWorker::OpenPackage(const QString &path) {
    const QString abs = QFileInfo(path).absoluteFilePath();
    if (!QFileInfo::exists(abs)) {
        emit OpenFailed(QString("The file %1 does not exist.").arg(abs));
        return;
    }

    /* quiet: the library log goes to the log buffer (shown in the log panel),
       not to stdout. Full read (not quick read) so params.json is loaded for
       the Parameters tab. */
    {
        QMutexLocker lock(&sqrlMutex);
        sqrl = std::make_unique<squirrel>(false, true);
        sqrl->SetPackagePath(abs);
        sqrl->SetFileMode(FileMode::ExistingPackage);
        sqrl->SetQuickRead(false);
    }

    /* Read() runs without the mutex held, so DrainLog() can follow its progress.
       sqrl is only replaced on this thread, so the pointer stays valid. */
    if (!sqrl->Read()) {
        emit OpenFailed(QString("%1 could not be read. Is it a squirrel package?").arg(abs));
        return;
    }

    tempDir = std::make_unique<QTemporaryDir>(QDir::tempPath() + "/squirrel-gui-XXXXXX");
    emit Opened(BuildSnapshot(sqrl.get()));
}

/* ------------------------------------------------------------ */
void PackageWorker::Validate() {
    if (!sqrl) {
        emit Validated(false, "No package is open.");
        return;
    }
    const bool ok = sqrl->Validate();
    emit Validated(ok, ok ? "The package is valid." : "The package is not valid. The log panel lists the problems.");
}

/* ------------------------------------------------------------ */
void PackageWorker::Extract(const ExtractRequest &req) {
    cancel = false;
    if (!sqrl) {
        emit ExtractFinished(false, "No package is open.");
        return;
    }
    QString m;
    if (!QDir().mkpath(req.destination)) {
        emit ExtractFinished(false, QString("Could not create %1").arg(req.destination));
        return;
    }

    if (req.plan.wholePackage) {
        emit ExtractProgress(0, 1);
        const bool ok = sqrl->Extract(req.destination, m);
        emit ExtractProgress(1, 1);
        emit ExtractFinished(ok, ok ? QString("Extracted to %1").arg(req.destination) : m);
        return;
    }

    const int total = req.plan.rowIDs.size();
    QStringList failures;
    for (int i = 0; i < total; i++) {
        if (cancel) {
            emit ExtractFinished(false, QString("Cancelled after %1 of %2").arg(i).arg(total));
            return;
        }
        emit ExtractProgress(i, total);
        QString outDir = req.destination;
        if (i < req.plan.subdirs.size())
            outDir += "/" + req.plan.subdirs[i];
        QDir().mkpath(outDir);
        if (!sqrl->ExtractObject(ObjectType(req.plan.objectType), req.plan.rowIDs[i], outDir, m))
            failures << m;
    }
    emit ExtractProgress(total, total);
    if (failures.isEmpty())
        emit ExtractFinished(true, QString("Extracted to %1").arg(req.destination));
    else
        emit ExtractFinished(false, failures.join("\n"));
}

/* ------------------------------------------------------------ */
void PackageWorker::ListFiles(int node, const QString &virtualPath) {
    QStringList files;
    QString m;
    if (!sqrl) {
        emit FilesListed(node, files, "No package is open.");
        return;
    }
    const QString sep = virtualPath.contains('\\') ? "\\" : "/";
    const QString prefix = virtualPath + sep;
    if (!sqrl->GetArchiveFileListing(sqrl->GetPackagePath(), prefix, files, m)) {
        emit FilesListed(node, QStringList(), m);
        return;
    }
    QStringList relative;
    for (const QString &f : files) {
        QString r = f.mid(prefix.size());
        if (!r.isEmpty())
            relative << r;
    }
    relative.sort(Qt::CaseInsensitive);
    emit FilesListed(node, relative, QString());
}

/* ------------------------------------------------------------ */
void PackageWorker::PrepareSeriesImages(int node, const QString &virtualPath) {
    if (!sqrl || !tempDir || !tempDir->isValid()) {
        emit SeriesImagesReady(node, SliceList(), "No package is open.");
        return;
    }

    /* each series is extracted once per session into the window's temp dir */
    const QString outDir = tempDir->filePath(QString("series_%1").arg(node));
    if (!QDir(outDir).exists()) {
        QDir().mkpath(outDir);
        const QString sep = virtualPath.contains('\\') ? "\\" : "/";
        QString m;
        if (!sqrl->ExtractArchiveFilesToDirectory(sqrl->GetPackagePath(), virtualPath + sep + "*", outDir, m)) {
            QDir(outDir).removeRecursively();
            emit SeriesImagesReady(node, SliceList(), m);
            return;
        }
    }

    QStringList files;
    QDirIterator it(outDir, QDir::Files, QDirIterator::Subdirectories);
    while (it.hasNext())
        files << it.next();

    for (const QString &f : files) {
        const QString lower = f.toLower();
        if (lower.endsWith(".nii") || lower.endsWith(".nii.gz")) {
            emit SeriesImagesReady(node, SliceList(), "This series is stored as NIfTI. The NIfTI viewer is planned for a later version.");
            return;
        }
    }

    QStringList candidates;
    for (const QString &f : files) {
        const QString lower = f.toLower();
        if (!lower.endsWith(".json") && !lower.endsWith(".txt") && !lower.endsWith(".csv"))
            candidates << f;
    }
    SliceList slices = ScanDicomSeries(candidates);
    if (slices.isEmpty())
        emit SeriesImagesReady(node, slices, "This series has no DICOM images to show.");
    else
        emit SeriesImagesReady(node, slices, QString());
}

/* ------------------------------------------------------------ */
/* Writes the edited package fields into the archive's squirrel.json (and the
   embedded squirrel.db) with WriteUpdate(), then sends a fresh snapshot. If the
   write fails, the in-memory fields go back to what the archive still holds. */
void PackageWorker::UpdatePackageInfo(const PackageInfo &info) {
    if (!sqrl) {
        emit UpdateFailed("No package is open.");
        return;
    }
    const QString path = sqrl->GetPackagePath();
    if (!QFileInfo(path).isWritable()) {
        emit UpdateFailed(QString("%1 is read-only, so the changes cannot be saved.").arg(QDir::toNativeSeparators(path)));
        return;
    }

    const PackageInfo before{sqrl->PackageName, sqrl->Description, sqrl->License, sqrl->Readme, sqrl->Changes, sqrl->Notes};
    const QString beforeDatetime = sqrl->Datetime;   /* WriteUpdate() stamps the write time */

    sqrl->PackageName = info.name;
    sqrl->Description = info.description;
    sqrl->License = info.license;
    sqrl->Readme = info.readme;
    sqrl->Changes = info.changes;
    sqrl->Notes = info.notes;
    sqrl->Log("Saving package information");

    if (!sqrl->WriteUpdate()) {
        sqrl->PackageName = before.name;
        sqrl->Description = before.description;
        sqrl->License = before.license;
        sqrl->Readme = before.readme;
        sqrl->Changes = before.changes;
        sqrl->Notes = before.notes;
        sqrl->Datetime = beforeDatetime;
        emit UpdateFailed("The package could not be updated. The log panel has the details.");
        return;
    }
    sqrl->Log("Package information saved");
    emit PackageUpdated(BuildSnapshot(sqrl.get()));
}

/* ------------------------------------------------------------ */
void PackageWorker::LoadObjectForEdit(const ObjectEdit &request) {
    if (!sqrl) {
        emit ObjectEditFailed("No package is open.");
        return;
    }
    ObjectEdit e = request;
    QString m;
    if (!LoadObjectEdit(sqrl.get(), e, m)) {
        emit ObjectEditFailed(m);
        return;
    }
    emit ObjectEditReady(e);
}

/* ------------------------------------------------------------ */
/* Same code path as `squirrel modify --operation update`: only the changed
   variables are sent, IDs and numbers are checked for duplicates, the package
   is resequenced, files move if a folder name changed, and squirrel.json is
   rewritten. */
void PackageWorker::UpdateObject(const ObjectEdit &edit) {
    if (!sqrl) {
        emit ObjectUpdated(false, "No package is open.", SnapshotPtr());
        return;
    }
    const QString path = sqrl->GetPackagePath();
    if (!QFileInfo(path).isWritable()) {
        emit ObjectUpdated(false, QString("%1 is read-only, so the changes cannot be saved.").arg(QDir::toNativeSeparators(path)), SnapshotPtr());
        return;
    }

    modification mod{};
    mod.operation = "update";
    mod.subjectID = edit.subjectID;
    mod.studyNumber = edit.studyNumber;
    mod.seriesNumber = edit.seriesNumber;
    mod.objectData = ObjectDataString(edit.changes);
    switch (edit.kind) {
        case NodeKind::Subject: mod.object = ObjectType::Subject; mod.objectID = edit.subjectID; break;
        case NodeKind::Study:   mod.object = ObjectType::Study; break;
        case NodeKind::Series:  mod.object = ObjectType::Series; break;
        default:
            emit ObjectUpdated(false, "This kind of object cannot be edited yet.", SnapshotPtr());
            return;
    }

    sqrl->Log(QString("Saving changes to %1").arg(edit.title));
    QString done, m;
    if (modify().UpdateObjectInPackage(sqrl.get(), mod, done, m)) {
        sqrl->Log(done);
        /* folders and node numbers may have changed: drop the cached series images */
        tempDir = std::make_unique<QTemporaryDir>(QDir::tempPath() + "/squirrel-gui-XXXXXX");
        emit ObjectUpdated(true, done, BuildSnapshot(sqrl.get()));
        return;
    }

    /* the in-memory database may have been changed before the failure; read
       the package again so the window shows what the file holds */
    sqrl->Log("Not saved: " + m);
    sqrl->Log("Reading the package again");
    {
        QMutexLocker lock(&sqrlMutex);
        const QString pending = sqrl->GetLogBuffer();   /* not yet shown in the log panel */
        sqrl = std::make_unique<squirrel>(false, true);
        if (!pending.isEmpty())
            sqrl->Log(pending.trimmed());
        sqrl->SetPackagePath(path);
        sqrl->SetFileMode(FileMode::ExistingPackage);
        sqrl->SetQuickRead(false);
    }
    tempDir = std::make_unique<QTemporaryDir>(QDir::tempPath() + "/squirrel-gui-XXXXXX");
    if (!sqrl->Read()) {
        emit ObjectUpdated(false, m + "\n\nThe package could not be read again afterwards.", SnapshotPtr());
        return;
    }
    emit ObjectUpdated(false, m, BuildSnapshot(sqrl.get()));
}
