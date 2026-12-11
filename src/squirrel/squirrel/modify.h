/* ------------------------------------------------------------------------------
  Squirrel modify.h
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

#ifndef MODIFY_H
#define MODIFY_H
#include "squirrel.h"

class modify
{
public:
    modify();

    bool DoModify(QString packagePath, const modification &mod, QString &m);
    bool AddObject(QString packagePath, const modification &mod, QString &m);
    bool RemoveObject(QString packagePath, const modification &mod, QString &m);
    bool UpdateObject(QString packagePath, const modification &mod, QString &m);
    bool UpdateObjectInPackage(squirrel *sqrl, const modification &mod, QString &done, QString &m); /* same, on an already-open package */
    bool SplitByModality(QString packagePath, const modification &mod, QString &m);
    bool RemovePHI(QString packagePath, const modification &mod, QString &m);
    bool RenumberSubjects(QString packagePath, const modification &mod, QString &m);
    bool EmbedDatabase(QString packagePath, const modification &mod, QString &m);
    bool MergePackages(QStringList inputPaths, QString outputPath, bool testOnly, bool renumberSubjects, int digits, QString &m);
    void PrintVariables(ObjectType object);
};

#endif // MODIFY_H
