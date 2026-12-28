import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_theme.dart';
import '../data/attendance_models.dart';

const _weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

/// Month calendar (Sunday first) coloured by AttendanceDayStatus.
class AttendanceCalendar extends StatelessWidget {
  const AttendanceCalendar({super.key, required this.days, this.onTapDay});

  final List<CalendarDay> days;
  final void Function(CalendarDay day)? onTapDay;

  @override
  Widget build(BuildContext context) {
    if (days.isEmpty) return const SizedBox.shrink();
    final lead = days.first.dayOfWeek; // blank cells before the 1st
    final cells = <Widget>[
      for (var i = 0; i < lead; i++) const SizedBox.shrink(),
      for (final d in days) _DayCell(day: d, onTap: onTapDay),
    ];
    return Column(
      children: [
        Row(
          children: [
            for (final w in _weekdays)
              Expanded(
                child: Center(
                  child: Text(w,
                      style: Theme.of(context)
                          .textTheme
                          .labelSmall
                          ?.copyWith(color: Brand.ink500)),
                ),
              ),
          ],
        ),
        const SizedBox(height: 6),
        GridView.count(
          crossAxisCount: 7,
          shrinkWrap: true,
          physics: const NeverScrollableScrollPhysics(),
          mainAxisSpacing: 4,
          crossAxisSpacing: 4,
          childAspectRatio: 1.05,
          children: cells,
        ),
      ],
    );
  }
}

class _DayCell extends StatelessWidget {
  const _DayCell({required this.day, this.onTap});
  final CalendarDay day;
  final void Function(CalendarDay)? onTap;

  @override
  Widget build(BuildContext context) {
    final has = day.status != AttStatus.none;
    final color = AttStatus.color(day.status);
    return Semantics(
      label: '${day.date} ${AttStatus.label(day.status)}',
      child: InkWell(
        key: ValueKey('cal-${day.date}'),
        borderRadius: BorderRadius.circular(8),
        onTap: onTap == null ? null : () => onTap!(day),
        child: Container(
          decoration: BoxDecoration(
            color: has ? color.withValues(alpha: 0.18) : Brand.ink100,
            borderRadius: BorderRadius.circular(8),
            border: Border.all(
              color: day.isToday ? Brand.brand600 : (has ? color : Colors.transparent),
              width: day.isToday ? 2 : 1,
            ),
          ),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Text('${day.day}',
                  style: const TextStyle(
                      fontWeight: FontWeight.w600, fontSize: 13)),
              if (has)
                Text(day.status,
                    style: TextStyle(
                        fontSize: 10,
                        fontWeight: FontWeight.w700,
                        color: color)),
            ],
          ),
        ),
      ),
    );
  }
}

class StatusLegend extends StatelessWidget {
  const StatusLegend({super.key});

  @override
  Widget build(BuildContext context) => Wrap(
        spacing: 12,
        runSpacing: 6,
        children: [
          for (final s in AttStatus.all)
            Row(mainAxisSize: MainAxisSize.min, children: [
              Container(
                width: 12,
                height: 12,
                decoration: BoxDecoration(
                    color: AttStatus.color(s),
                    borderRadius: BorderRadius.circular(3)),
              ),
              const SizedBox(width: 4),
              Text('$s ${AttStatus.label(s)}',
                  style: Theme.of(context).textTheme.bodySmall),
            ]),
        ],
      );
}
