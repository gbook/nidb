/* ------------------------------------------------------------------------------
  NIDB moduleMaintenance.h
  Copyright (C) 2004 - 2026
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
#ifndef MODULEMAINTENANCE_H
#define MODULEMAINTENANCE_H
#include "nidb.h"

class moduleMaintenance
{
public:
    moduleMaintenance(nidb *n);
    ~moduleMaintenance();

    int Run();

private:
    bool DumpSQLDatabase(QString &filename, qint64 &size, bool &skipped, QString &m);
    bool CleanOldSQLDumps(int days, int keepNewest, qint64 &numFiles, qint64 &numBytes, QString &m);
    bool CleanSelfSignups(qint64 &numPending, qint64 &numAttempts, QString &m);

    nidb *n;
};

#endif // MODULEMAINTENANCE_H
