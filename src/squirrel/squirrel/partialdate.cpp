/* ------------------------------------------------------------------------------
  Squirrel partialdate.cpp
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

#include "partialdate.h"

#include <tuple>

namespace {

/* fixed-width run of digits at pos, or -1 if out of range or not all digits.
   Hand-parsed rather than QDateTime::fromString() or a regex: Read() calls this
   for every date field of every row */
int Num(QStringView s, qsizetype pos, qsizetype len) {
    if (pos < 0 || pos + len > s.size())
        return -1;
    int v = 0;
    for (qsizetype i = pos; i < pos + len; i++) {
        if (!s[i].isDigit())
            return -1;
        v = v * 10 + s[i].digitValue();
    }
    return v;
}

QString Two(int v) { return QString::number(v).rightJustified(2, '0'); }

} // namespace

/* ------------------------------------------------------------ */
PartialDate PartialDate::FromString(const QString &text, bool *ok) {
    PartialDate d;
    if (ok)
        *ok = true;
    const QStringView s = QStringView(text).trimmed();
    if (s.isEmpty())
        return d;

    auto fail = [ok]() {
        if (ok)
            *ok = false;
        return PartialDate();
    };

    /* ----- date ----- */
    int y = Num(s, 0, 4);
    if (y < 0)
        return fail();
    int mo = 0, da = 0;
    qsizetype pos = 4;
    if (s.size() > 4 && s[4] == u'-') {
        /* YYYY-MM[-DD] */
        mo = Num(s, 5, 2);
        if (mo < 0)
            return fail();
        pos = 7;
        if (s.size() > 7 && s[7] == u'-') {
            da = Num(s, 8, 2);
            if (da < 0)
                return fail();
            pos = 10;
        }
    }
    else if (s.size() >= 8 && s[4].isDigit()) {
        /* compact YYYYMMDD */
        mo = Num(s, 4, 2);
        da = Num(s, 6, 2);
        if (mo < 0 || da < 0)
            return fail();
        pos = 8;
    }

    /* ----- optional time ----- */
    int h = -1, mi = 0, se = 0;
    if (pos < s.size()) {
        if (s[pos] != u' ' && s[pos] != u'T')
            return fail();
        qsizetype t = pos + 1;
        while (t < s.size() && s[t] == u' ')
            t++;
        if (t < s.size()) {
            h = Num(s, t, 2);
            if (h < 0)
                return fail();
            t += 2;
            const bool colons = t < s.size() && s[t] == u':';
            if (colons) {
                mi = Num(s, t + 1, 2);
                t += 3;
                if (t < s.size() && s[t] == u':') {
                    se = Num(s, t + 1, 2);
                    t += 3;
                }
            }
            else {
                /* compact HHMM[SS] */
                mi = Num(s, t, 2);
                t += 2;
                if (Num(s, t, 2) >= 0) {
                    se = Num(s, t, 2);
                    t += 2;
                }
            }
            if (mi < 0 || se < 0)
                return fail();
            /* fraction of a second: dropped */
            if (t < s.size() && (s[t] == u'.' || s[t] == u',')) {
                t++;
                while (t < s.size() && s[t].isDigit())
                    t++;
            }
            /* time zone: ignored */
            if (t < s.size() && (s[t] == u'Z' || s[t] == u'z'))
                t++;
            else if (t < s.size() && (s[t] == u'+' || s[t] == u'-'))
                t = s.size();
            if (t != s.size())
                return fail();
            if (h > 23 || mi > 59 || se > 60)
                return fail();
        }
    }

    /* ----- check ----- */
    if (y == 0)
        return d;                           /* 0000-00-00: unknown */
    if (mo > 12 || da > 31)
        return fail();
    if (mo == 0 && da != 0)
        return fail();                      /* a day without a month */
    if (mo > 0 && da > 0 && !QDate(y, mo, da).isValid())
        return fail();

    d.year = y;
    d.month = mo;
    d.day = da;
    if (d.IsFullDate() && h >= 0) {
        d.hour = h;
        d.minute = mi;
        d.second = se == 60 ? 59 : se;      /* leap second */
    }
    return d;
}

PartialDate PartialDate::FromDate(const QDate &dt) {
    PartialDate d;
    if (dt.isValid()) {
        d.year = dt.year();
        d.month = dt.month();
        d.day = dt.day();
    }
    return d;
}

PartialDate PartialDate::FromDateTime(const QDateTime &dt) {
    PartialDate d = FromDate(dt.date());
    if (dt.isValid() && d.IsFullDate()) {
        d.hour = dt.time().hour();
        d.minute = dt.time().minute();
        d.second = dt.time().second();
    }
    return d;
}

PartialDate PartialDate::Now() {
    return FromDateTime(QDateTime::currentDateTime());
}

QString PartialDate::Normalize(const QString &s, bool *ok) {
    bool good = true;
    const PartialDate d = FromString(s, &good);
    if (ok)
        *ok = good;
    return good ? d.ToString() : QString();
}

bool PartialDate::IsValidString(const QString &s) {
    bool ok = true;
    FromString(s, &ok);
    return ok;
}

/* ------------------------------------------------------------ */
PartialDate PartialDate::YearOnly() const {
    PartialDate d;
    d.year = year;
    return d;
}

PartialDate PartialDate::WithoutTime() const {
    PartialDate d = *this;
    d.hour = -1;
    d.minute = 0;
    d.second = 0;
    return d;
}

QDate PartialDate::ToDate() const {
    return IsFullDate() ? QDate(year, month, day) : QDate();
}

QDateTime PartialDate::ToDateTime() const {
    if (!IsFullDate())
        return QDateTime();
    return QDateTime(ToDate(), HasTime() ? QTime(hour, minute, second) : QTime(0, 0));
}

QString PartialDate::ToString() const {
    if (IsEmpty())
        return QString();
    QString s = QString("%1-%2-%3").arg(QString::number(year).rightJustified(4, '0'), Two(month), Two(day));
    if (HasTime())
        s += QString(" %1:%2:%3").arg(Two(hour), Two(minute), Two(second));
    return s;
}

QString PartialDate::ToIsoString() const {
    if (IsEmpty())
        return QString();
    QString s = QString::number(year).rightJustified(4, '0');
    if (month > 0)
        s += "-" + Two(month);
    if (day > 0)
        s += "-" + Two(day);
    if (HasTime())
        s += QString("T%1:%2:%3").arg(Two(hour), Two(minute), Two(second));
    return s;
}

/* ------------------------------------------------------------ */
bool PartialDate::operator==(const PartialDate &o) const {
    return std::tie(year, month, day, hour, minute, second) == std::tie(o.year, o.month, o.day, o.hour, o.minute, o.second);
}

bool PartialDate::operator<(const PartialDate &o) const {
    return std::tie(year, month, day, hour, minute, second) < std::tie(o.year, o.month, o.day, o.hour, o.minute, o.second);
}
