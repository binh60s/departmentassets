# Module kiểm kê – Department Assets

Bổ sung module kiểm kê cho plugin GLPI 10.0.x. Không thay thế danh sách tài sản và cấu hình cột hiện có.

## Data model

- inventories: đợt kiểm kê, trạng thái và mốc snapshot/khóa.
- inventory_sheets: phiếu theo Entity/phòng ban.
- inventory_assets: bản chụp bất biến của tài sản GLPI, gồm Entity tài sản, người sử dụng thực tế, vị trí, serial và JSON snapshot.
- inventory_relations: quan hệ máy tính – thiết bị ngoại vi lấy từ liên kết GLPI.
- inventory_results: kết quả kiểm tra vật lý cho từng tài sản.
- inventory_discoveries: tài sản phát hiện ngoài danh sách; chỉ ghi nhận, không tự tạo tài sản GLPI.
- inventory_documents: liên kết hồ sơ kiểm kê với Documents của GLPI.
- inventory_approvals: quyết định xác nhận phiếu/đợt.
- inventory_actions: công việc xử lý chênh lệch.
- inventory_logs: nhật ký thao tác.

## Cài đặt / cập nhật

1. Sao lưu database GLPI.
2. Cập nhật plugin vào thư mục plugins/departmentassets.
3. Với bản 1.0.11, vào Setup > Plugins, chọn Uninstall rồi Install lại để chạy nâng cấp schema. Hook uninstall giữ nguyên dữ liệu; thao tác cài đặt sẽ thêm thông tin lưu ở cấp Sheet và chuyển kết quả cũ sang Boolean. Không thao tác nếu chưa có bản sao lưu.
4. Kết quả cũ được chuyển theo quy tắc: found/checked = 1 (Có); các trạng thái còn lại = 0 (Không). Dữ liệu hiện tại của hệ thống TS24 đã được kiểm tra gồm 584 dòng pending, vì vậy cả 584 dòng sẽ thành 0 (Không). Không còn trạng thái Chưa kiểm.
5. Mỗi Sheet có một nút SAVE để lưu toàn bộ checkbox và ghi chú trong một transaction. Người lưu và thời điểm lưu gần nhất được ghi ở cấp Sheet.
6. Mở Tools > Trưởng ban kiểm kê.
5. Tạo đợt ở phạm vi Entity phù hợp. Khi chốt snapshot toàn công ty, người thao tác phải chọn Root entity và có quyền truy cập đệ quy đến các phòng ban cần kiểm kê.
6. Kiểm tra số lượng và phạm vi phiếu trước khi triển khai kiểm kê thực tế.

## Nguyên tắc an toàn

- Snapshot không tự đồng bộ lại khi tài sản GLPI thay đổi.
- Không tự tạo tài sản GLPI khi phát hiện tài sản ngoài danh sách.
- Không thay đổi quyền Documents. Tệp vẫn được quản lý và kiểm tra theo quyền GLPI.
- Uninstall plugin không xóa các bảng kiểm kê để tránh mất hồ sơ lịch sử.
- Ở phiên bản 1.0.11, quản trị đợt còn giới hạn theo quyền GLPI `config UPDATE`; phiên bản 1.0.12 bổ sung phân công người xác nhận Sheet, xác nhận theo Entity và điều kiện chốt toàn đợt như mô tả bên dưới.


## Quy trình xác nhận và chốt đợt (1.0.12)

1. Trưởng ban kiểm kê (tài khoản có quyền GLPI `config UPDATE`) tạo đợt và tạo snapshot như trước.
2. Tại trang chi tiết đợt, quản lý phân công một User đang hoạt động cho từng Sheet. Chọn trưởng phòng/người đại diện phòng ban có quyền truy cập Entity tương ứng trong GLPI.
3. Nhân viên kiểm kê cập nhật checkbox Có/Không và ghi chú, sau đó nhấn SAVE. Mỗi lần lưu cập nhật người lưu/thời điểm lưu ở cấp Sheet và ghi nhật ký thao tác.
4. User được phân công mở Sheet, rà soát kết quả và nhấn **XÁC NHẬN SHEET**. Quản lý có quyền `config UPDATE` cũng có thể xác nhận thay người được phân công trong trường hợp cần xử lý ngoại lệ. Xác nhận chỉ thực hiện sau khi Sheet đã được SAVE.
5. Sheet đã xác nhận chuyển trạng thái `confirmed` và khóa việc SAVE.
6. Quản lý chỉ có thể **CHỐT ĐỢT KIỂM KÊ** khi có ít nhất một Sheet và tất cả Sheet trong đợt đều ở trạng thái `confirmed`. Khi chốt, hệ thống lưu `closed_by`, `closed_at`, `locked_at` và ghi nhật ký.
7. Sau khi chốt, các Sheet chỉ xem; kết quả không thể thay đổi qua giao diện kiểm kê.
8. Trang **Báo cáo kiểm kê** hiển thị tổng hợp theo Sheet/phòng ban và chi tiết từng tài sản; hỗ trợ in từ trình duyệt và xuất CSV UTF-8 để mở bằng Excel.

## Cập nhật schema 1.0.12

- Bổ sung `closed_by` và `closed_at` vào bảng đợt kiểm kê.
- Giữ nguyên dữ liệu các bảng hiện tại; migration chỉ bổ sung hai cột nếu chưa tồn tại.
- Sau khi cập nhật mã nguồn, vào Setup > Plugins, chọn Department Assets > Uninstall rồi Install lại để chạy schema migration. Hook Uninstall giữ nguyên dữ liệu kiểm kê. Vẫn cần sao lưu database trước khi thực hiện.
- Phiên bản này vẫn dùng quyền quản trị đợt hiện có: tạo snapshot, phân công và chốt đợt yêu cầu GLPI `config UPDATE`; xác nhận Sheet cho User được phân công (hoặc quản lý có quyền trên). User được phân công phải có quyền truy cập Entity của Sheet.


## Quy trình xác nhận và mở khóa Sheet (1.0.13)

- Không phân công người xác nhận thủ công trên từng Sheet. Người xác nhận được xác định theo quyền truy cập Entity và Profile GLPI.
- Người có quyền `config UPDATE` và quyền truy cập Entity của đợt (Trưởng ban kiểm kê) có thể mở khóa Sheet đã xác nhận khi đợt còn mở.
- Mở khóa chuyển Sheet về trạng thái `open`, xóa thông tin xác nhận hiện hành để phòng ban xác nhận lại; không xóa kết quả kiểm kê, ghi chú hoặc lịch sử phê duyệt.
- Hệ thống ghi nhật ký người thực hiện và thời điểm khóa/mở; không yêu cầu nhập lý do.


## Quy trình sau kiểm kê (1.0.17)

- Chỉ mở khu vực xử lý sau kiểm kê khi đợt có trạng thái `closed`; snapshot và kết quả kiểm kê gốc tiếp tục được giữ nguyên.
- Trang **Xử lý sau kiểm kê** đối chiếu danh sách snapshot với kết quả Có/Không, hiển thị tài sản không tìm thấy và ghi nhận tài sản phát hiện ngoài snapshot.
- Tài sản phát hiện thêm được lưu riêng trong `inventory_discoveries`; không tự tạo bản ghi trong GLPI. Việc bổ sung vào danh mục tài sản GLPI vẫn là quyết định và thao tác riêng của người có thẩm quyền.
- Công việc xử lý được lưu trong `inventory_actions`, gắn với Sheet và tài sản snapshot, có nội dung xử lý, người nhận, hạn xử lý và trạng thái Chưa thực hiện / Đang thực hiện / Hoàn tất.
- Chỉ tài khoản có quyền quản lý đợt (GLPI `config UPDATE` và quyền truy cập Entity quản lý đợt) mới được tạo tài sản phát hiện thêm hoặc giao/cập nhật công việc. Danh sách hiển thị và truy vấn vẫn giới hạn theo Entity của Sheet mà người dùng được phép truy cập.
- Các thao tác được ghi vào nhật ký kiểm kê. Không thay đổi quyền Profile GLPI và không sửa quyền Documents.
- Trang xử lý có thể in danh sách công việc BM-09. Báo cáo kiểm kê có phần BM-08 (tổng hợp theo phòng ban) và BM-07 (chi tiết tài sản theo Sheet, kèm phụ lục tài sản phát hiện ngoài snapshot); hỗ trợ in và CSV. Đây là biểu mẫu vận hành nội bộ ở phiên bản đầu, cần được đối chiếu với mẫu nội bộ đã phê duyệt trước khi dùng làm hồ sơ chính thức.
- Không cần migration schema cho phiên bản này vì các bảng `inventory_discoveries`, `inventory_actions` và `inventory_logs` đã có từ các phiên bản trước.


## Quy trình rà soát Draft và Snapshot bất biến (1.0.18)

1. Tạo đợt kiểm kê ở trạng thái **Nháp**. Chưa tạo Sheet và chưa ghi Snapshot.
2. Mở **Rà soát phạm vi** để xem tổng tài sản theo Entity, bao gồm Entity không có tài sản, số lượng dự kiến đưa vào và số lượng bị loại trừ.
3. Kiểm tra tài sản không đọc được do quyền GLPI theo từng Entity. Snapshot bị chặn nếu các tài sản này còn nằm trong Entity được đưa vào; có thể điều chỉnh quyền hoặc loại toàn bộ Sheet/Entity tương ứng với lý do.
4. Kiểm tra các liên kết máy tính – thiết bị ngoại vi. Nếu hai tài sản có Entity khác nhau, hệ thống cảnh báo và không tự chuyển thiết bị ngoại vi sang Entity của máy tính. Sửa Entity gốc trong GLPI hoặc loại trừ một phía với lý do.
5. Có thể loại trừ từng tài sản hoặc toàn bộ Sheet/Entity, bắt buộc ghi lý do; có thể khôi phục trong khi đợt vẫn là Nháp. Các thao tác chỉ thay đổi phạm vi Draft và nhật ký plugin, không sửa hoặc xóa tài sản GLPI.
6. Khi phạm vi hợp lệ, người quản lý xác nhận và tạo Snapshot. Sheet chỉ được tạo cho Entity có tài sản thực sự được đưa vào; mỗi tài sản nằm ở Sheet theo Entity gốc của chính nó.
7. Sau Snapshot, danh sách tài sản, Entity và quan hệ thuộc Snapshot là bất biến. Không hỗ trợ thêm, xóa hoặc chuyển tài sản trong Snapshot.
8. Đợt chỉ được xóa khi chưa hoàn thành và chưa chốt. Nếu tất cả Sheet đã xác nhận hoặc đợt đã chốt, thao tác xóa bị từ chối. Khi đủ điều kiện, hệ thống xóa trong một transaction các bản ghi kiểm kê, Snapshot và dữ liệu phụ thuộc; không xóa tài sản GLPI gốc hoặc Documents GLPI được liên kết.
9. Khi đợt đã hoàn thành/chốt, hồ sơ được giữ lại để tra cứu.

## Cập nhật lên 1.0.18

- Cập nhật plugin theo cơ chế Update của GLPI. Hàm update chỉ tạo bổ sung hai bảng loại trừ Draft (inventory_exclusions, inventory_sheet_exclusions) bằng CREATE TABLE IF NOT EXISTS; không xóa bảng hoặc dữ liệu kiểm kê hiện có.
- Không Uninstall/Install lại plugin để cập nhật phiên bản này.
- Trước khi cập nhật vẫn cần sao lưu database và thư mục plugin theo quy trình vận hành. Chỉ thực hiện sau khi mã nguồn đã được kiểm thử trên môi trường phù hợp.
- Xóa dữ liệu kiểm thử chỉ là bước quản trị riêng sau khi triển khai và xác minh; không nằm trong migration 1.0.18.


## Cấu hình / Thông số (1.0.21)

- Snapshot mới lưu trường `configuration` trong `snapshot_json`; snapshot cũ không có trường này vẫn được hiển thị an toàn với giá trị trống.
- Computer dùng logic tổng hợp Model, CPU, RAM, HDD và SSD của Computer Summary; Monitor và CCDC (`glpi_plugin_genericobject_ccdcbanghes`) lấy `comment`; các loại tài sản khác để trống.
- Danh sách tài sản phòng ban tự bổ sung cột cho tùy chọn đã lưu của người dùng; danh sách CCDC có thêm Search Option `Cấu hình/Thông số` trỏ đến `comment` hiện có.
- Không thêm cột vào bảng GLPI hoặc Generic Objects và không sửa GLPI Core.
