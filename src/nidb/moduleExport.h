/* ------------------------------------------------------------------------------
  NIDB moduleExport.h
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

#ifndef MODULEEXPORT_H
#define MODULEEXPORT_H
#include "nidb.h"
#include "archiveio.h"
#include "imageio.h"
#include "remotenidbconnection.h"
#include "squirrel.h"

/**
 * @brief The moduleExport class handles exports from the archive. This includes sending data to FTP, NFS, remote NiDB and manages the writing of NDA, BIDS, and squirrel formats
 */
class moduleExport
{
public:
    moduleExport(nidb *a);
    ~moduleExport();
    int Run();

    QString GetExportStatus(int exportid);
    bool SetExportStatus(int exportid, QString status, QString msg = "");
    bool SetExportedPath(int exportRowID, QString path);

    bool GetExportSeriesList(int exportid);

    bool ExportLocal(int exportid, QString exporttype, QString nfsdir, QStringList downloadflags, QString filetype, QString dirformat, int preserveseries, bool gzip, int anonymize, QString behformat, QString behdirrootname, QString behdirseriesname, QString bidsreadme, QStringList niftiflags, QStringList bidsflags, QString squirreltitle, QString squirreldesc, QStringList squirrelflags, QString &status, QString &msg);
    bool ExportNDA(int exportid, bool csvonly, QStringList ndaflags, QString &exportstatus, QString &msg);
    bool ExportBIDS(int exportid, QString bidsreadme, QStringList bidsflags, QString &outdir, QString &exportstatus, QString &msg);
    bool ExportToRemoteNiDB(int exportid, remoteNiDBConnection &conn, QString &exportstatus, QString &msg);
    bool ExportToRemoteFTP(int exportid, QString remoteftpusername, QString remoteftppassword, QString remoteftpserver, int remoteftpport, QString remoteftppath, QString &exportstatus, QString &msg);
    bool ExportSquirrel(int exportid, QString squirreltitle, QString squirreldesc, QStringList downloadflags, QStringList squirrelflags, QString &exportstatus, QString &outdir, QString &msg);
    bool ExportPackage(int exportid, QString &exportstatus, QString &msg);
    bool ExportPublicDownload(int exportid, int publicdownloadid, QStringList downloadflags, QString filetype, QString squirreltitle, QString squirreldesc, QStringList squirrelflags, QString &exportstatus, QString &msg);
    void SetPublicDownloadStatus(int publicdownloadid, QString status);
    bool ExportDicomAE(int exportid, int dicomaeid, QString &exportstatus, QString &msg);

    bool WriteNDARHeader(QString headerfile, QString modality, QStringList &log);
    bool WriteNDARSeries(QString file, QString imagefile, QString behfile, QString behdesc, qint64 seriesid, QString modality, QString indir, QStringList &log);

    QString SendRemoteNiDBRequest(QString server, QString username, QString password, QString action, QList<QPair<QString, QString>> fields, QString file);
    int StartRemoteNiDBTransaction(QString remotenidbserver, QString remotenidbusername, QString remotenidbpassword, QString &m);
    void EndRemoteNiDBTransaction(int tid, QString remotenidbserver, QString remotenidbusername, QString remotenidbpassword, QString &m);

    QString GetNDAMapping(int projectRowID, QString protocol, QString modality);

    /* create a multilevel hash s[uid][study][series]['attribute'] to store the series */
    QMap<QString, QMap<int, QMap<int, QMap<QString, QString> > > > s;

private:
    nidb *n;
    archiveIO *io;
    imageIO *img;
};

#endif // MODULEEXPORT_H
