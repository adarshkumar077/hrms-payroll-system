import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../auth/data/auth_controller.dart';

typedef Json = Map<String, dynamic>;

class Shift {
  Shift(this.json);
  final Json json;
  String get id => json['id'] as String;
  String get code => (json['code'] ?? '') as String;
  String get name => (json['name'] ?? '') as String;
  String get startTime => (json['startTime'] ?? '') as String;
  String get endTime => (json['endTime'] ?? '') as String;
  int get breakMinutes => (json['breakMinutes'] as num?)?.toInt() ?? 0;
  int get graceMinutes => (json['graceMinutes'] as num?)?.toInt() ?? 0;
  bool get isOvernight => json['isOvernight'] == true;
  int? get overtimeAfterMinutes =>
      (json['overtimeAfterMinutes'] as num?)?.toInt();
  bool get isActive => json['isActive'] != false;
}

final _hhmm = RegExp(r'^([01]\d|2[0-3]):[0-5]\d$');
bool isValidTime(String? v) => v != null && _hhmm.hasMatch(v.trim());

class ShiftsRepository {
  ShiftsRepository(this.api);
  final ApiClient api;

  List<Json> _list(List<dynamic> l) =>
      l.map((e) => (e as Map).cast<String, dynamic>()).toList();

  /// Lists shifts; seeds the defaults when none exist (HR / Super Admin),
  /// like the web screen.
  Future<List<Shift>> list({bool seedIfEmpty = true}) async {
    var res = _list(await api.get<List<dynamic>>('/shifts'));
    if (res.isEmpty && seedIfEmpty) {
      res = _list(await api.post<List<dynamic>>('/shifts/seed-defaults'));
    }
    return res.map(Shift.new).toList();
  }

  Future<Shift> create(Json body) async =>
      Shift(await api.post<Json>('/shifts', body: body));

  Future<Shift> update(String id, Json body) async =>
      Shift(await api.put<Json>('/shifts/$id', body: body));

  Future<List<Json>> roster(String date) async => _list(
      await api.get<List<dynamic>>('/shifts/roster', query: {'from': date, 'to': date}));

  Future<void> assign(String employeeId, String shiftId, String date,
          {String? notes}) =>
      api.post<dynamic>('/shifts/assign', body: {
        'employeeId': employeeId,
        'shiftId': shiftId,
        'date': date,
        if (notes != null && notes.isNotEmpty) 'notes': notes,
      });

  Future<void> assignBulk(
          List<String> employeeIds, String shiftId, String date) =>
      api.post<dynamic>('/shifts/assign/bulk',
          body: {'shiftId': shiftId, 'date': date, 'employeeIds': employeeIds});

  Future<List<Json>> pendingChanges() async => _list(await api
      .get<List<dynamic>>('/shift-changes', query: {'status': 'PENDING'}));

  Future<void> review(String id, String status, {String? note}) =>
      api.post<dynamic>('/shift-changes/$id/review', body: {
        'status': status,
        if (note != null && note.isNotEmpty) 'reviewNote': note,
      });
}

final shiftsRepoProvider =
    Provider((ref) => ShiftsRepository(ref.watch(apiClientProvider)));

final shiftsProvider = FutureProvider.autoDispose<List<Shift>>(
  (ref) => ref.watch(shiftsRepoProvider).list(),
  retry: (_, _) => null,
);

class RosterDateNotifier extends Notifier<String> {
  @override
  String build() => DateTime.now().toIso8601String().substring(0, 10);
  void set(String d) => state = d;
}

final rosterDateProvider =
    NotifierProvider<RosterDateNotifier, String>(RosterDateNotifier.new);

final rosterProvider = FutureProvider.autoDispose<List<Json>>(
  (ref) => ref.watch(shiftsRepoProvider).roster(ref.watch(rosterDateProvider)),
  retry: (_, _) => null,
);

final shiftChangesProvider = FutureProvider.autoDispose<List<Json>>(
  (ref) => ref.watch(shiftsRepoProvider).pendingChanges(),
  retry: (_, _) => null,
);
