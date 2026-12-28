import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../auth/data/auth_controller.dart';

const kHolidayTypes = <(String, String)>[
  ('FESTIVAL', 'Festival Holiday'),
  ('OFFICE', 'Office Holiday'),
  ('NATIONAL', 'National Holiday'),
  ('COMPANY', 'Company Holiday'),
  ('OPTIONAL', 'Optional Holiday'),
];

String holidayTypeLabel(String t) =>
    kHolidayTypes.where((e) => e.$1 == t).map((e) => e.$2).firstOrNull ?? t;

class Holiday {
  Holiday({
    required this.id,
    required this.name,
    required this.date,
    required this.type,
    required this.scope,
    required this.isPaid,
    this.systemTag,
    this.dayStatus,
  });

  final String id;
  final String name;

  /// YYYY-MM-DD
  final String date;
  final String type;
  final String scope;
  final bool isPaid;
  final String? systemTag;

  /// `WO` = designated weekly off; `PH` = holiday.
  final String? dayStatus;

  bool get isWeeklyOff => dayStatus == 'WO';
  bool get lastSaturdayOverride => systemTag == 'LAST_SATURDAY_OVERRIDE';
  DateTime get dateTime => DateTime.parse(date);

  factory Holiday.fromJson(Map<String, dynamic> j) => Holiday(
        id: j['id'] as String,
        name: (j['name'] ?? '') as String,
        date: (j['date'] as String).substring(0, 10),
        type: (j['type'] ?? '') as String,
        scope: (j['scope'] ?? 'ALL') as String,
        isPaid: j['isPaid'] != false,
        systemTag: j['systemTag'] as String?,
        dayStatus: j['dayStatus'] as String?,
      );
}

class HolidaysRepository {
  HolidaysRepository(this.api);
  final ApiClient api;

  List<Holiday> _parse(List<dynamic> l) => l
      .map((e) => Holiday.fromJson((e as Map).cast<String, dynamic>()))
      .toList()
    ..sort((a, b) => a.date.compareTo(b.date));

  /// HR / Admin list. Non-managers use the self-service calendar.
  Future<List<Holiday>> list(int year, {required bool manage}) async {
    if (manage) {
      return _parse(
          await api.get<List<dynamic>>('/holidays', query: {'year': year}));
    }
    final res =
        await api.get<Map<String, dynamic>>('/me/holidays', query: {'year': year});
    return _parse((res['holidays'] as List?) ?? const []);
  }

  Future<void> create(Map<String, dynamic> body) =>
      api.post<dynamic>('/holidays', body: body);

  Future<void> update(String id, Map<String, dynamic> body) =>
      api.put<dynamic>('/holidays/$id', body: body);

  Future<void> delete(String id) => api.delete<dynamic>('/holidays/$id');
}

final holidaysRepoProvider =
    Provider((ref) => HolidaysRepository(ref.watch(apiClientProvider)));

class HolidayYearNotifier extends Notifier<int> {
  @override
  int build() => DateTime.now().year;
  void set(int y) => state = y;
}

final holidayYearProvider =
    NotifierProvider<HolidayYearNotifier, int>(HolidayYearNotifier.new);

final holidaysProvider = FutureProvider.autoDispose<List<Holiday>>(
  (ref) {
    final user = ref.watch(authControllerProvider).user;
    return ref.watch(holidaysRepoProvider).list(
          ref.watch(holidayYearProvider),
          manage: user?.isAdminRole ?? false,
        );
  },
  retry: (_, _) => null,
);
